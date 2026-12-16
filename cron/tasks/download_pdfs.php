<?php

/**
 * MIRROR BILLS' PDFS
 *
 * Copies the PDF of each version of the session's bills' text from LIS to S3, and records its URL
 * in bills_full_text.pdf_url. See RsMachine\BillPdfs.
 *
 * A scheduled run gets up to 100 PDFs. Run against a past session (run.php --session=<id>
 * download_pdfs), it gets all of that session's.
 */

declare(strict_types=1);

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use RsMachine\BillPdfs;
use RsMachine\StateFile;
use RsMachine\TaskContext;
use RsMachine\TaskResult;

return function (TaskContext $ctx): TaskResult {
    if ($ctx->dbh === null) {
        return TaskResult::failed('there is no database connection');
    }

    try {
        $s3 = new S3Client([
            'version' => 'latest',
            'region' => getenv('AWS_DEFAULT_REGION') ?: 'us-east-1',
        ]);
    } catch (Throwable $e) {
        return TaskResult::failed('could not initialize the S3 client: ' . $e->getMessage());
    }

    $suffix = defined('SESSION_SUFFIX') ? (string) SESSION_SUFFIX : '';
    $limit = defined('SESSION_OVERRIDE') ? PHP_INT_MAX : 100;

    $statePath = $ctx->cronPath('bill-pdf-retry.json');
    $retryAt = StateFile::load($statePath);

    $pdfs = new BillPdfs($ctx->dbh, $s3, new Import($ctx->log), $ctx->log);
    try {
        $counts = $pdfs->run(
            $ctx->sessionId,
            BillPdfs::prefix($ctx->sessionYear, $suffix),
            $retryAt,
            $limit,
            time(),
            $ctx->memcached
        );
    } catch (AwsException $e) {
        return TaskResult::failed('could not list the PDFs in S3: ' . $e->getAwsErrorMessage());
    }

    if (!StateFile::save($statePath, $retryAt, array_keys($retryAt))) {
        $ctx->log->put('Could not save ' . $statePath . '.', 4);
    }

    if ($counts['failed'] > 0 && $counts['stored'] === 0 && $counts['linked'] === 0) {
        return TaskResult::failed('none of the ' . $counts['failed'] . ' PDFs could be retrieved');
    }

    return TaskResult::completed($counts);
};
