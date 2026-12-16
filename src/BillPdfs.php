<?php

declare(strict_types=1);

namespace RsMachine;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Import;
use Log;
use Memcached;
use PDO;
use PDOException;

/**
 * Mirrors the PDF of each version of a session's bills' text (each row of bills_full_text: "HB1",
 * "HB1H1", "HB1ER", "CHAP0350") from LIS to S3, as bills/<year>/<version>.pdf (a special
 * session's in bills/<year>/<suffix>/, as the website's URLs have it), and records its URL in
 * bills_full_text.pdf_url, for cron/tasks/download_pdfs.php.
 *
 * LIS has a PDF of nearly every version that bills_full_text stores. The governor's
 * recommendations ("SB666G") are the exception, and LIS publishes some versions' PDFs after their
 * text, so a version without one is asked about again a week later (NO_PDF_RETRY), and one whose
 * PDF couldn't be retrieved, a day later (FAILURE_RETRY), rather than on every run.
 */
final readonly class BillPdfs
{
    public const string BUCKET = 'downloads.richmondsunlight.com';

    /** How long to wait before asking LIS again for a version it had no PDF of. */
    public const int NO_PDF_RETRY = 7 * 86400;

    /** How long to wait before trying again to get a version whose PDF couldn't be retrieved. */
    public const int FAILURE_RETRY = 86400;

    /** PDFs smaller than this are taken to be errors, not bills. */
    private const int MINIMUM_SIZE = 1024;

    public function __construct(
        private PDO $dbh,
        private S3Client $s3,
        private Import $import,
        private Log $log,
    ) {
    }

    /**
     * Where a session's PDFs go in the bucket: "bills/2026/", or for a special session,
     * "bills/2026/1/".
     */
    public static function prefix(int $year, string $suffix = ''): string
    {
        return 'bills/' . $year . '/' . ($suffix !== '' ? $suffix . '/' : '');
    }

    /**
     * Whether a bills_full_text number is a version of a bill ("HB1", "SJ50ER2", "HB1266EH1") or a
     * chapter ("CHAP0350"), rather than one of the few malformed numbers stored long ago.
     */
    public static function isVersionNumber(string $number): bool
    {
        return preg_match('/^(?:[a-z]{2}\d{1,4}[a-z0-9]{0,4}|chap\d{1,4})$/i', $number) === 1;
    }

    /**
     * The session's versions without a PDF, newest first.
     *
     * @return list<array{id: int, bill_id: int, bill: string, number: string}>
     */
    public function missing(int $sessionId): array
    {
        $stmt = $this->dbh->prepare(
            'SELECT bills_full_text.id, bills_full_text.bill_id, bills.number AS bill, bills_full_text.number
             FROM bills_full_text
             JOIN bills ON bills.id = bills_full_text.bill_id
             WHERE bills_full_text.session_id = ? AND bills_full_text.pdf_url IS NULL
             ORDER BY bills_full_text.date_introduced DESC, bills_full_text.id DESC'
        );
        $stmt->execute([$sessionId]);

        $versions = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $number = trim((string) $row['number']);
            if (!self::isVersionNumber($number) || !self::isVersionNumber(trim((string) $row['bill']))) {
                continue;
            }
            $versions[] = [
                'id' => (int) $row['id'],
                'bill_id' => (int) $row['bill_id'],
                'bill' => trim((string) $row['bill']),
                'number' => $number,
            ];
        }

        return $versions;
    }

    /**
     * The PDFs already in the bucket directly under a prefix (not a special session's, under it).
     *
     * @return array<string, true> By key.
     * @throws AwsException If the bucket can't be listed.
     */
    public function mirrored(string $prefix): array
    {
        $keys = [];
        $pages = $this->s3->getPaginator('ListObjectsV2', [
            'Bucket' => self::BUCKET,
            'Prefix' => $prefix,
            'Delimiter' => '/',
        ]);
        foreach ($pages as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                $key = (string) ($object['Key'] ?? '');
                if (strtolower(substr($key, -4)) === '.pdf') {
                    $keys[$key] = true;
                }
            }
        }

        return $keys;
    }

    /**
     * Mirror the PDFs of up to $limit of the session's versions that lack them. Versions whose PDF
     * is already in the bucket (stored by a run that couldn't then record its URL) are recorded
     * without being downloaded, and don't count toward the limit.
     *
     * @param array<int, int> $retryAt When to ask LIS again about versions it had no PDF of, or whose
     *                                 PDF couldn't be retrieved, by bills_full_text ID. Updated in
     *                                 place, keeping only versions still without a PDF.
     * @return array{stored: int, linked: int, no_pdf: int, failed: int, waiting: int, remaining: int}
     * @throws AwsException If the bucket can't be listed.
     */
    public function run(
        int $sessionId,
        string $prefix,
        array &$retryAt,
        int $limit,
        int $now,
        ?Memcached $mc = null
    ): array {
        $counts = ['stored' => 0, 'linked' => 0, 'no_pdf' => 0, 'failed' => 0, 'waiting' => 0, 'remaining' => 0];
        $missing = $this->missing($sessionId);
        $retryAt = array_intersect_key($retryAt, array_flip(array_column($missing, 'id')));
        $mirrored = $this->mirrored($prefix);
        $changedBills = [];
        $attempts = 0;

        foreach ($missing as $version) {
            $key = $prefix . strtolower($version['number']) . '.pdf';

            if (isset($mirrored[$key])) {
                if ($this->record($version, $key)) {
                    $counts['linked']++;
                    $changedBills[$version['bill_id']] = true;
                    unset($retryAt[$version['id']]);
                }
                continue;
            }

            if (isset($retryAt[$version['id']]) && $retryAt[$version['id']] > $now) {
                $counts['waiting']++;
                continue;
            }

            if ($attempts >= $limit) {
                $counts['remaining']++;
                continue;
            }
            $attempts++;

            $result = $this->fetch($version);
            if ($result === null) {
                $counts['no_pdf']++;
                $retryAt[$version['id']] = $now + self::NO_PDF_RETRY;
                continue;
            }
            if ($result === false) {
                $counts['failed']++;
                $retryAt[$version['id']] = $now + self::FAILURE_RETRY;
                continue;
            }

            try {
                $this->s3->putObject([
                    'Bucket' => self::BUCKET,
                    'Key' => $key,
                    'Body' => $result,
                    // No ACL: the bucket's policy makes everything in it public.
                    'ContentType' => 'application/pdf',
                    'CacheControl' => 'public, max-age=86400',
                ]);
            } catch (AwsException $e) {
                $this->log->put('Could not upload the PDF of ' . $version['number'] . ' to S3: '
                    . $e->getAwsErrorMessage(), 5);
                $counts['failed']++;
                $retryAt[$version['id']] = $now + self::FAILURE_RETRY;
                continue;
            }

            unset($retryAt[$version['id']]);
            $counts['stored']++;
            if ($this->record($version, $key)) {
                $changedBills[$version['bill_id']] = true;
            }
        }

        BillCache::forget($mc, array_keys($changedBills));

        return $counts;
    }

    /**
     * Get a version's PDF from LIS.
     *
     * @param array{id: int, bill_id: int, bill: string, number: string} $version
     * @return string|false|null The PDF; null if LIS has none; false if it couldn't be retrieved.
     */
    private function fetch(array $version): string|false|null
    {
        $this->import->bill_number = strtoupper($version['bill']);
        $this->import->document_number = strtoupper($version['number']);

        $pdf = $this->import->get_bill_pdf_api();
        if ($pdf === null) {
            return null;
        }
        if (!is_string($pdf) || trim($pdf) === '') {
            $this->log->put('Could not retrieve the PDF of ' . $version['number'] . ' ('
                . strtoupper($version['bill']) . ').', 5);
            return false;
        }
        if (strlen($pdf) < self::MINIMUM_SIZE) {
            $this->log->put('The PDF of ' . $version['number'] . ' is under 1 KB, so it was not saved.', 4);
            return null;
        }

        return $pdf;
    }

    /**
     * Record a version's PDF's URL, retrying if the row is locked (full_text.php may be updating
     * it). A version whose URL isn't recorded is recorded by the next run, from the bucket.
     *
     * @param array{id: int, bill_id: int, bill: string, number: string} $version
     */
    private function record(array $version, string $key): bool
    {
        $stmt = $this->dbh->prepare('UPDATE bills_full_text SET pdf_url = ? WHERE id = ?');
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $stmt->execute(['https://' . self::BUCKET . '/' . $key, $version['id']]);
                return true;
            } catch (PDOException $e) {
                $locked = stripos($e->getMessage(), 'Lock wait timeout') !== false
                    || stripos($e->getMessage(), 'deadlock') !== false;
                if (!$locked || $attempt === 3) {
                    $this->log->put('Could not record the PDF URL of ' . $version['number'] . ': '
                        . $e->getMessage(), 4);
                    return false;
                }
                sleep(5);
            }
        }

        return false;
    }
}
