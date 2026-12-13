<?php

use PHPUnit\Framework\TestCase;
use RsMachine\FormerWebsites;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * Serves canned responses instead of asking the Wayback Machine.
 */
class FormerWebsitesStub extends FormerWebsites
{
    /** @var list<string> */
    public array $requested = [];

    /**
     * @param array<string, string>                     $cdx   CDX responses' bodies, by site URL.
     * @param array<string, ?array{status: int, body: string}> $pages Captures, by address.
     */
    public function __construct(private array $cdx = [], private array $pages = [], private readonly bool $down = false)
    {
    }

    protected function get(string $url): ?array
    {
        $this->requested[] = $url;
        if ($this->down) {
            return null;
        }
        if (str_starts_with($url, 'https://web.archive.org/cdx/')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            return ['status' => 200, 'body' => $this->cdx[$query['url']] ?? '[]'];
        }

        return $this->pages[$url] ?? ['status' => 404, 'body' => ''];
    }

    protected function pause(int $seconds): void
    {
    }
}

class FormerWebsitesTest extends TestCase
{
    private const string SITE = 'http://www.example.com/';

    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        try {
            $connection = new Database()->connect();
        } catch (Throwable) {
            $connection = false;
        }
        if ($connection instanceof PDO) {
            $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo = $connection;
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo instanceof PDO && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private static function cdx(array $timestamps, string $original = 'http://www.example.com:80/'): string
    {
        $rows = [['timestamp', 'original']];
        foreach ($timestamps as $timestamp) {
            $rows[] = [$timestamp, $original];
        }
        return json_encode($rows);
    }

    private static function page(string $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    public function testIsArchived(): void
    {
        $this->assertTrue(FormerWebsites::isArchived('https://web.archive.org/web/20131226122740/http://example.com/'));
        $this->assertFalse(FormerWebsites::isArchived('http://www.example.com/'));
        $this->assertFalse(FormerWebsites::isArchived('https://web.archive.org.example.com/'));
    }

    public function testCaptureUrl(): void
    {
        $this->assertSame(
            'https://web.archive.org/web/20131226122740/http://example.com/',
            FormerWebsites::captureUrl('20131226122740', 'http://example.com:80/')
        );
        $this->assertSame(
            'https://web.archive.org/web/20131226122740/https://example.com/about',
            FormerWebsites::captureUrl('20131226122740', 'https://example.com:443/about')
        );
        $this->assertSame(
            'https://web.archive.org/web/20131226122740/http://example.com:8080/',
            FormerWebsites::captureUrl('20131226122740', 'http://example.com:8080/')
        );
    }

    public function testCdxUrl(): void
    {
        $url = FormerWebsites::cdxUrl(self::SITE, new DateTimeImmutable('2014-01-07'));
        $this->assertStringContainsString('to=20140107000000', $url);
        $this->assertStringContainsString('&filter=statuscode%3A200&filter=mimetype%3Atext%2Fhtml&', $url);
        $this->assertStringContainsString('url=http%3A%2F%2Fwww.example.com%2F', $url);
    }

    public function testCaptures(): void
    {
        $this->assertSame(
            [
                ['timestamp' => '20130703081902', 'original' => 'http://example.com/'],
                ['timestamp' => '20131226122740', 'original' => 'http://example.com/'],
            ],
            FormerWebsites::captures(json_encode([
                ['timestamp', 'original'],
                ['20130703081902', 'http://example.com/'],
                ['not a timestamp', 'http://example.com/'],
                ['20131226122740', 'http://example.com/'],
            ]))
        );
        $this->assertSame([], FormerWebsites::captures('[]'), 'no captures');
        $this->assertSame([], FormerWebsites::captures(''), 'an empty response');
    }

    public function testTheLatestGoodCapture(): void
    {
        $prefix = 'https://web.archive.org/web/';
        $stub = new FormerWebsitesStub(
            [self::SITE => self::cdx(['20120101000000', '20130101000000', '20131201000000'])],
            [
                $prefix . '20131201000000id_/http://www.example.com:80/' => self::page('This domain is for sale!'),
                $prefix . '20130101000000id_/http://www.example.com:80/' => self::page('<h1>Delegate Doe</h1>'),
            ],
        );

        $this->assertSame(
            'https://web.archive.org/web/20130101000000/http://www.example.com/',
            $stub->goodCapture(self::SITE, new DateTimeImmutable('2014-01-07'))
        );
    }

    public function testNoGoodCapture(): void
    {
        $prefix = 'https://web.archive.org/web/';
        $stub = new FormerWebsitesStub(
            [self::SITE => self::cdx(['20130101000000', '20131201000000'])],
            [
                $prefix . '20131201000000id_/http://www.example.com:80/' => self::page('Website Expired'),
                $prefix . '20130101000000id_/http://www.example.com:80/' => self::page('  '),
            ],
        );
        $this->assertNull($stub->goodCapture(self::SITE, new DateTimeImmutable('2014-01-07')));

        $this->assertNull(new FormerWebsitesStub()->goodCapture(self::SITE, new DateTimeImmutable('2014-01-07')));
    }

    public function testTheWaybackMachineDown(): void
    {
        $this->expectException(RuntimeException::class);
        new FormerWebsitesStub([], [], true)->goodCapture(self::SITE, new DateTimeImmutable('2014-01-07'));
    }

    public function testArchive(): void
    {
        if (!$this->pdo instanceof PDO) {
            $this->markTestSkipped('No database connection is available.');
        }
        $dbh = $this->pdo;
        $dbh->beginTransaction();

        $today = new DateTimeImmutable('today');
        $term_id = (int) $dbh->query('SELECT id FROM terms ORDER BY id LIMIT 1')->fetchColumn();
        $dbh->prepare('UPDATE terms SET url = :url, date_ended = :ended WHERE id = :id')->execute([
            ':url' => self::SITE,
            ':ended' => $today->modify('-1 day')->format('Y-m-d'),
            ':id' => $term_id,
        ]);

        $terms = FormerWebsites::terms($dbh, $today, 1);
        $this->assertSame($term_id, $terms[0]['id'], 'the most recently ended term comes first');

        $stub = new FormerWebsitesStub(
            [self::SITE => self::cdx(['20250101000000'])],
            ['https://web.archive.org/web/20250101000000id_/http://www.example.com:80/' => self::page('<h1>Doe</h1>')],
        );
        $capture = 'https://web.archive.org/web/20250101000000/http://www.example.com/';
        $url = static fn() => $dbh->query('SELECT url FROM terms WHERE id = ' . $term_id)->fetchColumn();

        $results = $stub->archive($dbh, null, $today, false, 1);
        $this->assertNull($results['stopped']);
        $this->assertSame($capture, $results['results'][0]['capture']);
        $this->assertSame(self::SITE, $url(), 'without applying, nothing changes');

        $stub->archive($dbh, null, $today, true, 1);
        $this->assertSame($capture, $url());

        $this->assertNotContains(
            $term_id,
            array_column(FormerWebsites::terms($dbh, $today), 'id'),
            'a converted term isn’t converted again'
        );
    }

    public function testArchiveWithTheWaybackMachineDown(): void
    {
        if (!$this->pdo instanceof PDO) {
            $this->markTestSkipped('No database connection is available.');
        }
        $dbh = $this->pdo;
        $dbh->beginTransaction();
        $today = new DateTimeImmutable('today');
        $dbh->prepare('UPDATE terms SET url = :url, date_ended = :ended WHERE id = (SELECT MIN(id) FROM terms)')
            ->execute([':url' => self::SITE, ':ended' => $today->modify('-1 day')->format('Y-m-d')]);

        $stub = new FormerWebsitesStub([], [], true);
        $results = $stub->archive($dbh, null, $today, true, 3);
        $this->assertSame([], $results['results']);
        $this->assertStringContainsString('didn’t answer', (string) $results['stopped']);
        $this->assertCount(1, $stub->requested, 'it stops at the first failure');
    }

    public function testRefusalIsntTheCapturesFault(): void
    {
        $this->expectException(RuntimeException::class);
        new FormerWebsitesStub(
            [self::SITE => self::cdx(['20130101000000'])],
            ['https://web.archive.org/web/20130101000000id_/http://www.example.com:80/' => ['status' => 429, 'body' => '']],
        )->goodCapture(self::SITE, new DateTimeImmutable('2014-01-07'));
    }
}
