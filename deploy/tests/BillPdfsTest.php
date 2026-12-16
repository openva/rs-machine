<?php

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use PHPUnit\Framework\TestCase;
use RsMachine\BillPdfs;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';

/**
 * Plays LIS: get_bill_pdf_api() returns what's scripted for each version, by its number.
 */
final class BillPdfsImport extends Import
{
    /** @var list<string> The versions asked for, as "BILL/VERSION". */
    public array $asked = [];

    /** @param array<string, string|false|null> $pdfs By version number. */
    public function __construct(Log $log, private readonly array $pdfs = [])
    {
        parent::__construct($log);
    }

    public function get_bill_pdf_api(?string $destinationPath = null)
    {
        $this->asked[] = $this->bill_number . '/' . $this->document_number;

        return array_key_exists($this->document_number, $this->pdfs) ? $this->pdfs[$this->document_number] : false;
    }
}

/**
 * RsMachine\BillPdfs, which mirrors the PDF of each version of a session's bills' text to S3. S3's
 * replies are played by the SDK's MockHandler, and LIS's by BillPdfsImport.
 */
final class BillPdfsTest extends TestCase
{
    private const int SESSION_ID = 252;
    private const string PREFIX = 'bills/2099/';
    private const int NOW = 4_000_000_000;

    private ?PDO $dbh = null;

    /** @var list<CommandInterface> */
    private array $commands = [];

    /** @var list<string> Keys already in the bucket. */
    private array $inBucket = [];

    private bool $uploadsFail = false;

    /** What was logged, as [message, level]. */
    private ?Log $log = null;

    protected function tearDown(): void
    {
        if ($this->dbh instanceof PDO) {
            $this->cleanUp($this->dbh);
        }
    }

    private function database(): PDO
    {
        $dbh = @new Database()->connect();
        if (!($dbh instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->cleanUp($dbh);

        return $this->dbh = $dbh;
    }

    private function cleanUp(PDO $dbh): void
    {
        $dbh->exec('DELETE FROM bills_full_text WHERE session_id = ' . self::SESSION_ID);
        $dbh->exec('DELETE FROM bills WHERE session_id = ' . self::SESSION_ID);
    }

    private function insertBill(string $number): int
    {
        $this->dbh->prepare('INSERT INTO bills (number, session_id, chamber, chief_patron_id, date_created)
            VALUES (?, ?, "house", 1, NOW())')->execute([$number, self::SESSION_ID]);

        return (int) $this->dbh->lastInsertId();
    }

    private function insertVersion(int $bill, string $number, string $date, ?string $pdfUrl = null): int
    {
        $this->dbh->prepare('INSERT INTO bills_full_text (bill_id, number, session_id, date_introduced, pdf_url, date_created)
            VALUES (?, ?, ?, ?, ?, NOW())')->execute([$bill, $number, self::SESSION_ID, $date, $pdfUrl]);

        return (int) $this->dbh->lastInsertId();
    }

    private function pdfUrl(int $version): ?string
    {
        $url = $this->dbh->query('SELECT pdf_url FROM bills_full_text WHERE id = ' . $version)->fetchColumn();

        return $url === false ? null : $url;
    }

    /** @param array<string, string|false|null> $pdfs */
    private function pdfs(array $pdfs = [], ?BillPdfsImport &$import = null): BillPdfs
    {
        $mock = new MockHandler();
        $handler = function (CommandInterface $command) use (&$handler, $mock) {
            $this->commands[] = $command;
            $mock->append($handler);
            if ($command->getName() === 'ListObjectsV2') {
                return new Result(['Contents' => array_map(static fn($key) => ['Key' => $key], $this->inBucket)]);
            }
            if ($this->uploadsFail) {
                return new AwsException('Access Denied', $command);
            }
            return new Result([]);
        };
        $mock->append($handler);
        $s3 = new S3Client([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => $mock,
        ]);
        $this->log = new class () extends Log {
            /** @var list<array{0: string, 1: int}> */
            public array $logged = [];

            public function __construct()
            {
            }

            public function put($message, $level = 3)
            {
                $this->logged[] = [$message, $level];
                return true;
            }
        };
        $import = new BillPdfsImport($this->log, $pdfs);

        return new BillPdfs($this->database(), $s3, $import, $this->log);
    }

    /** @return list<string> The keys uploaded. */
    private function uploaded(): array
    {
        $keys = [];
        foreach ($this->commands as $command) {
            if ($command->getName() === 'PutObject') {
                $keys[] = $command['Key'];
            }
        }
        return $keys;
    }

    private static function pdf(): string
    {
        return '%PDF-1.7' . str_repeat(' ', 2000);
    }

    public function testPrefix(): void
    {
        $this->assertSame('bills/2026/', BillPdfs::prefix(2026));
        $this->assertSame('bills/2026/1/', BillPdfs::prefix(2026, '1'));
    }

    public function testIsVersionNumber(): void
    {
        foreach (['HB1', 'hb1', 'SB666ER2', 'HB1266EH1', 'SJ50ER', 'HB1180E', 'CHAP0350', 'SB666G'] as $number) {
            $this->assertTrue(BillPdfs::isVersionNumber($number), $number);
        }
        foreach (['', 'S', 'HB', 'B9', '1/2/3', 'HB1-2', 'CHAP'] as $number) {
            $this->assertFalse(BillPdfs::isVersionNumber($number), $number);
        }
    }

    public function testEachVersionGetsItsOwnPdf(): void
    {
        $pdfs = $this->pdfs(['HB1' => self::pdf(), 'HB1ER' => self::pdf(), 'CHAP0350' => self::pdf()], $import);
        $bill = $this->insertBill('hb1');
        $introduced = $this->insertVersion($bill, 'hb1', '2099-01-10');
        $enrolled = $this->insertVersion($bill, 'HB1ER', '2099-03-01');
        $chapter = $this->insertVersion($bill, 'CHAP0350', '2099-04-01');

        $retry = [];
        $counts = $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 10, self::NOW);

        $this->assertSame(3, $counts['stored']);
        $this->assertSame(['HB1/CHAP0350', 'HB1/HB1ER', 'HB1/HB1'], $import->asked, 'newest first, each by name');
        $this->assertSame(['bills/2099/chap0350.pdf', 'bills/2099/hb1er.pdf', 'bills/2099/hb1.pdf'], $this->uploaded());
        $this->assertSame('https://downloads.richmondsunlight.com/bills/2099/hb1.pdf', $this->pdfUrl($introduced));
        $this->assertSame('https://downloads.richmondsunlight.com/bills/2099/hb1er.pdf', $this->pdfUrl($enrolled));
        $this->assertSame('https://downloads.richmondsunlight.com/bills/2099/chap0350.pdf', $this->pdfUrl($chapter));
        $this->assertSame([], $retry);
    }

    public function testVersionsWithPdfsAndMalformedNumbersAreLeftAlone(): void
    {
        $pdfs = $this->pdfs(['HB2' => self::pdf()], $import);
        $bill = $this->insertBill('hb2');
        $this->insertVersion($bill, 'HB2', '2099-01-10', 'https://example.com/hb2.pdf');
        $this->insertVersion($bill, 'B9', '2099-01-11');

        $retry = [];
        $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 10, self::NOW);

        $this->assertSame([], $import->asked);
    }

    public function testAPdfAlreadyInTheBucketIsRecordedWithoutDownloadingIt(): void
    {
        $this->inBucket = ['bills/2099/hb3.pdf', 'bills/2099/1/hb3h1.pdf'];
        $pdfs = $this->pdfs([], $import);
        $bill = $this->insertBill('hb3');
        $introduced = $this->insertVersion($bill, 'HB3', '2099-01-10');
        $this->insertVersion($bill, 'HB3H1', '2099-01-20');

        $retry = [];
        $counts = $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 0, self::NOW);

        $this->assertSame(1, $counts['linked']);
        $this->assertSame(1, $counts['remaining'], 'a special session\'s PDF of the same name doesn\'t count');
        $this->assertSame([], $import->asked);
        $this->assertSame('https://downloads.richmondsunlight.com/bills/2099/hb3.pdf', $this->pdfUrl($introduced));
        $this->assertSame('/', $this->commands[0]['Delimiter']);
    }

    public function testAVersionWithoutAPdfIsAskedAboutAgainAWeekLater(): void
    {
        $pdfs = $this->pdfs(['SB4G' => null], $import);
        $bill = $this->insertBill('sb4');
        $recommendation = $this->insertVersion($bill, 'SB4G', '2099-04-01');

        $retry = [];
        $counts = $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 10, self::NOW);
        $this->assertSame(1, $counts['no_pdf']);
        $this->assertSame([$recommendation => self::NOW + BillPdfs::NO_PDF_RETRY], $retry);
        $this->assertNull($this->pdfUrl($recommendation));

        $counts = $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 10, self::NOW + 86400);
        $this->assertSame(1, $counts['waiting']);
        $this->assertCount(1, $import->asked);

        $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 10, self::NOW + BillPdfs::NO_PDF_RETRY);
        $this->assertCount(2, $import->asked);
    }

    public function testAFailureIsTriedAgainTheNextDayAndLogged(): void
    {
        $pdfs = $this->pdfs([], $import);
        $bill = $this->insertBill('hb5');
        $version = $this->insertVersion($bill, 'HB5', '2099-01-10');

        $retry = [];
        $counts = $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 10, self::NOW);

        $this->assertSame(1, $counts['failed']);
        $this->assertSame([$version => self::NOW + BillPdfs::FAILURE_RETRY], $retry);
        $this->assertContains(['Could not retrieve the PDF of HB5 (HB5).', 5], $this->log->logged);
    }

    public function testATinyPdfIsntSaved(): void
    {
        $pdfs = $this->pdfs(['HB6' => '%PDF-1.7'], $import);
        $bill = $this->insertBill('hb6');
        $version = $this->insertVersion($bill, 'HB6', '2099-01-10');

        $retry = [];
        $counts = $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 10, self::NOW);

        $this->assertSame(1, $counts['no_pdf']);
        $this->assertSame([], $this->uploaded());
        $this->assertNull($this->pdfUrl($version));
    }

    public function testAFailedUploadIsntRecorded(): void
    {
        $this->uploadsFail = true;
        $pdfs = $this->pdfs(['HB7' => self::pdf()], $import);
        $bill = $this->insertBill('hb7');
        $version = $this->insertVersion($bill, 'HB7', '2099-01-10');

        $retry = [];
        $counts = $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 10, self::NOW);

        $this->assertSame(1, $counts['failed']);
        $this->assertNull($this->pdfUrl($version));
        $this->assertSame([$version => self::NOW + BillPdfs::FAILURE_RETRY], $retry);
    }

    public function testTheLimitCountsOnlyRequestsToLis(): void
    {
        $pdfs = $this->pdfs(['HB8' => self::pdf(), 'HB8H1' => self::pdf(), 'HB8E' => self::pdf()], $import);
        $bill = $this->insertBill('hb8');
        $this->insertVersion($bill, 'HB8', '2099-01-10');
        $this->insertVersion($bill, 'HB8H1', '2099-01-20');
        $this->insertVersion($bill, 'HB8E', '2099-01-21');

        $retry = [];
        $counts = $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 2, self::NOW);

        $this->assertSame(2, $counts['stored']);
        $this->assertSame(1, $counts['remaining']);
        $this->assertSame(['HB8/HB8E', 'HB8/HB8H1'], $import->asked);
    }

    public function testTheRetryTimesKeepOnlyVersionsStillWithoutPdfs(): void
    {
        $pdfs = $this->pdfs(['HB9' => self::pdf()], $import);
        $bill = $this->insertBill('hb9');
        $version = $this->insertVersion($bill, 'HB9', '2099-01-10');

        $retry = [$version => self::NOW - 1, 999_999_999 => self::NOW + 100];
        $pdfs->run(self::SESSION_ID, self::PREFIX, $retry, 10, self::NOW);

        $this->assertSame([], $retry);
    }
}
