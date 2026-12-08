<?php

use Aws\Exception\AwsException;
use Aws\S3\S3Client;

###
# Download PDFs of legislation
#
# PURPOSE
# Downloads PDFs from the legislature's website to store locally.
#
###

if (!class_exists('\Aws\S3\S3Client')) {
    include_once __DIR__ . '/../includes/vendor/autoload.php';
}

/*
 * Define the directory where the PDFs will be stored.
 */
$s3_bucket = 'downloads.richmondsunlight.com';
$s3_prefix = 'bills/' . SESSION_YEAR . '/';

if (!isset($log) || !($log instanceof Log)) {
    $log = new Log();
}

try {
    $s3_client = new S3Client([
        'version' => 'latest',
        'region' => getenv('AWS_DEFAULT_REGION') ?: 'us-east-1',
    ]);
} catch (Exception $e) {
    $log->put('Could not initialize S3 client: ' . $e->getMessage(), 5);
    return;
}

$mirrored = [];
try {
    $params = [
        'Bucket' => $s3_bucket,
        'Prefix' => $s3_prefix,
    ];

    do {
        $response = $s3_client->listObjectsV2($params);

        if (!empty($response['Contents'])) {
            foreach ($response['Contents'] as $object) {
                if (!isset($object['Key'])) {
                    continue;
                }
                $key = $object['Key'];
                if (strtolower(substr($key, -4)) !== '.pdf') {
                    continue;
                }
                $mirrored[] = strtolower(basename($key, '.pdf'));
            }
        }

        if (!empty($response['IsTruncated']) && !empty($response['NextContinuationToken'])) {
            $params['ContinuationToken'] = $response['NextContinuationToken'];
        } else {
            break;
        }
    } while (true);
} catch (AwsException $e) {
    $log->put('Could not list existing PDFs in S3: ' . $e->getAwsErrorMessage(), 5);
    return;
}

$mirrored = array_values(array_unique($mirrored));

/*
 * Get a list of every bill. This isn't necessarily the plain number (e.g., HB1), but may include
 * the revision number (e.g., HB1H3), which is why we get it from the bill text table.
 */
$sql = 'SELECT bills_full_text.number
		FROM bills_full_text
		LEFT JOIN bills
		    ON bills_full_text.bill_id = bills.id
		WHERE
            bills.session_id = ' . SESSION_ID . ' AND
            bills_full_text.pdf_url IS NULL
        ORDER BY RAND()';
$result = mysqli_query($GLOBALS['db'], $sql);
$bills = array();
while ($tmp = mysqli_fetch_array($result)) {
    $bills[] = strtolower($tmp['number']);
}

/*
 * Reduce our list of bills to only those that we don't have mirrored as PDFs.
 */
$bills = array_diff($bills, $mirrored);

/*
 * Iterate through the bills and retrieve each one.
 */
$import = new Import($log);

/*
 * Limit the number of bills processed in one run.
 */
$bill_tally = 0;
$bill_limit = 10;

foreach ($bills as $bill) {
    $bill = trim($bill);
    if ($bill === '') {
        continue;
    }

    if (preg_match('/^[a-z]{2,3}\d{1,4}$/', $bill) !== 1) {
        $log->put('Skipping ' . $bill . ' because it’s not a standard bill number.', 2);
        continue;
    }

    $bill_tally += 1;
    if ($bill_tally > $bill_limit) {
        break;
    }

    $document_number = strtoupper($bill);
    $key = $s3_prefix . strtolower($bill) . '.pdf';

    $import->bill_number = $document_number;
    $import->document_number = null;
    $import->lis_session_id = SESSION_LIS_ID;

    $binary = $import->get_bill_pdf_api();
    if ($binary === false || trim($binary) === '') {
        $log->put('Could not retrieve PDF for ' . $document_number . '.', 5);
        continue;
    }

    if (strlen($binary) < 1024) {
        $log->put(
            'The PDF for ' . $document_number . ' is under 1 KB, so it will not be saved',
            2
        );
        continue;
    }

    try {
        $s3_client->putObject([
            'Bucket' => $s3_bucket,
            'Key' => $key,
            'Body' => $binary,
            // No ACL: the bucket's policy makes everything in it public.
            'ContentType' => 'application/pdf',
            'CacheControl' => 'public, max-age=86400',
        ]);
        $log->put('Retrieved PDF for ' . $document_number . ' and stored it at https://'
            . $s3_bucket . '/' . $key . '.', 2);

        // Record the URL in the database with error handling.
        try {
            $pdfUrl = 'https://' . $s3_bucket . '/' . $key;
            $escapedUrl = mysqli_real_escape_string($GLOBALS['db'], $pdfUrl);
            $escapedNumber = mysqli_real_escape_string($GLOBALS['db'], $bill);
            $maxRetries = 3;
            $retryDelaySeconds = 5;

            for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
                $sql = 'UPDATE bills_full_text
                        SET pdf_url = "' . $escapedUrl . '"
                        WHERE
                            session_id = ' . SESSION_ID . ' AND
                            number = "' . $escapedNumber . '"';
                if (mysqli_query($GLOBALS['db'], $sql)) {
                    break;
                }

                $errorMessage = mysqli_error($GLOBALS['db']);
                $isLockWait = (stripos($errorMessage, 'Lock wait timeout') !== false)
                    || (stripos($errorMessage, 'deadlock') !== false);

                if (!$isLockWait || $attempt === $maxRetries) {
                    throw new Exception('MySQL error: ' . $errorMessage);
                }

                $log->put(
                    'Lock wait storing PDF URL for ' . $document_number . ' (attempt '
                    . $attempt . '/' . $maxRetries . '), retrying in '
                    . $retryDelaySeconds . 's.',
                    4
                );
                sleep($retryDelaySeconds);
            }
        } catch (Exception $dbException) {
            $log->put('Warning: could not store PDF URL for ' . $document_number
                . ': ' . $dbException->getMessage(), 4);
        }
    } catch (AwsException $e) {
        $log->put('Could not upload PDF for ' . $document_number . ' to S3: '
            . $e->getAwsErrorMessage(), 5);
    }
}
