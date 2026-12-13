<?php

use PHPUnit\Framework\TestCase;
use RsMachine\Bluesky;
use RsMachine\BlueskyPosts;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * Bluesky, which posts to Bluesky, with a stand-in for Bluesky's API; and BlueskyPosts, which
 * records the posts.
 */
class BlueskyTest extends TestCase
{
    private const string DATE = '2099-01-15';

    private ?PDO $dbh = null;

    protected function tearDown(): void
    {
        $this->dbh?->prepare('DELETE FROM bluesky_posts WHERE date = ?')->execute([self::DATE]);
    }

    public function testMakesAPostWithLinks(): void
    {
        $text = "The House defeated a ‘bag tax’ bill (HB 341).\n\nMore from the day:";
        $start = strpos($text, 'HB 341');
        $record = Bluesky::record(
            $text,
            [['start' => $start, 'end' => $start + 6, 'uri' => 'https://www.richmondsunlight.com/bill/2026/hb341/']],
            ['uri' => 'https://www.richmondsunlight.com/day/2026-01-26/', 'title' => 'The General Assembly', 'description' => 'What happened.'],
            new DateTimeImmutable('2026-01-26 19:31:02.5', new DateTimeZone('America/New_York'))
        );

        $this->assertSame('app.bsky.feed.post', $record['$type']);
        $this->assertSame($text, $record['text']);
        $this->assertSame('2026-01-27T00:31:02.500Z', $record['createdAt']);
        $this->assertSame(['en'], $record['langs']);
        // Bytes, not characters: the curly quotes before it are three bytes each.
        $this->assertSame(['byteStart' => 41, 'byteEnd' => 47], $record['facets'][0]['index']);
        $this->assertSame('app.bsky.richtext.facet#link', $record['facets'][0]['features'][0]['$type']);
        $this->assertSame('app.bsky.embed.external', $record['embed']['$type']);
        $this->assertSame('https://www.richmondsunlight.com/day/2026-01-26/', $record['embed']['external']['uri']);

        // Without links or a card, it has neither.
        $plain = Bluesky::record('Hello.');
        $this->assertArrayNotHasKey('facets', $plain);
        $this->assertArrayNotHasKey('embed', $plain);
    }

    public function testRefusesWhatBlueskyWouldRefuse(): void
    {
        // Flags are one character each, as Bluesky counts them (with PHP's intl extension; without
        // it, two, which errs on the safe side).
        $this->assertSame('app.bsky.feed.post', Bluesky::record(str_repeat('🇺🇸', function_exists('grapheme_strlen') ? 300 : 150))['$type']);

        $this->expectException(RuntimeException::class);
        Bluesky::record(str_repeat('x', 301));
    }

    public function testRefusesALinkOutsideTheText(): void
    {
        $this->expectException(RuntimeException::class);
        Bluesky::record('Short.', [['start' => 2, 'end' => 20, 'uri' => 'https://example.com/']]);
    }

    public function testLogsInAndPosts(): void
    {
        $requests = [];
        $bluesky = new Bluesky('richmondsunlight.com', 'app-pass', function (string $url, array $headers, string $body) use (&$requests) {
            $requests[] = ['url' => $url, 'headers' => $headers, 'body' => json_decode($body, true)];
            return str_ends_with($url, 'createSession')
                ? ['status' => 200, 'body' => '{"accessJwt":"jwt1","did":"did:plc:abc","handle":"richmondsunlight.com"}']
                : ['status' => 200, 'body' => '{"uri":"at://did:plc:abc/app.bsky.feed.post/3kxyz","cid":"bafy1"}'];
        });
        $bluesky->login();
        $where = $bluesky->post(Bluesky::record('Hello.'));

        $this->assertSame(['uri' => 'at://did:plc:abc/app.bsky.feed.post/3kxyz', 'cid' => 'bafy1'], $where);
        $this->assertSame('https://bsky.social/xrpc/com.atproto.server.createSession', $requests[0]['url']);
        $this->assertSame(['identifier' => 'richmondsunlight.com', 'password' => 'app-pass'], $requests[0]['body']);
        $this->assertNotContains('Authorization: Bearer jwt1', $requests[0]['headers']);
        $this->assertSame('https://bsky.social/xrpc/com.atproto.repo.createRecord', $requests[1]['url']);
        $this->assertContains('Authorization: Bearer jwt1', $requests[1]['headers']);
        $this->assertSame('did:plc:abc', $requests[1]['body']['repo']);
        $this->assertSame('app.bsky.feed.post', $requests[1]['body']['collection']);
        $this->assertSame('Hello.', $requests[1]['body']['record']['text']);

        $this->assertSame('https://bsky.app/profile/did:plc:abc/post/3kxyz', BlueskyPosts::url($where['uri']));
    }

    public function testSaysWhyBlueskyRefused(): void
    {
        $bluesky = new Bluesky('richmondsunlight.com', 'wrong', fn() => [
            'status' => 401,
            'body' => '{"error":"AuthenticationRequired","message":"Invalid identifier or password"}',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('com.atproto.server.createSession failed (HTTP 401): AuthenticationRequired: Invalid identifier or password');
        $bluesky->login();
    }

    public function testWontPostWithoutLoggingIn(): void
    {
        $bluesky = new Bluesky('richmondsunlight.com', 'app-pass', fn() => ['status' => 200, 'body' => '{}']);

        $this->expectException(RuntimeException::class);
        $bluesky->post(Bluesky::record('Hello.'));
    }

    public function testPostsADayOnlyOnce(): void
    {
        $dbh = $this->dbh();
        $written = ['source' => 'model', 'draft' => 'Fine.', 'problems' => []];

        // A dry run doesn't count.
        BlueskyPosts::add($dbh, self::DATE, 'Fine.', $written, 'gpt', 'dry-run');
        $this->assertFalse(BlueskyPosts::posted($dbh, self::DATE));

        // Nor does a failure, which can be tried again.
        $id = BlueskyPosts::add($dbh, self::DATE, 'Fine.', $written, 'gpt', 'posting');
        $this->assertTrue(BlueskyPosts::posted($dbh, self::DATE));
        BlueskyPosts::failed($dbh, $id, 'Bluesky was down');
        $this->assertFalse(BlueskyPosts::posted($dbh, self::DATE));

        $id = BlueskyPosts::add($dbh, self::DATE, 'Fine.', $written, 'gpt', 'posting');
        BlueskyPosts::succeeded($dbh, $id, ['uri' => 'at://did:plc:abc/app.bsky.feed.post/3kxyz', 'cid' => 'bafy1']);
        $this->assertTrue(BlueskyPosts::posted($dbh, self::DATE));

        $row = $dbh->query('SELECT status, uri, draft, date_posted FROM bluesky_posts WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('posted', $row['status']);
        $this->assertSame('at://did:plc:abc/app.bsky.feed.post/3kxyz', $row['uri']);
        $this->assertNull($row['draft']);
        $this->assertNotNull($row['date_posted']);
    }

    public function testKeepsTheModelsRejectedDraft(): void
    {
        $dbh = $this->dbh();
        $id = BlueskyPosts::add($dbh, self::DATE, 'The House met.', [
            'source' => 'template',
            'draft' => 'The House passed HB 9999.',
            'problems' => ['HB 9999 is not one of the bills given.'],
        ], 'gpt', 'dry-run');

        $row = $dbh->query('SELECT source, draft, problems FROM bluesky_posts WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['source' => 'template', 'draft' => 'The House passed HB 9999.', 'problems' => 'HB 9999 is not one of the bills given.'], $row);
    }

    private function dbh(): PDO
    {
        $database = new Database();
        $this->dbh = $database->connect();
        if (!$this->dbh) {
            $this->markTestSkipped('The database isn’t available.');
        }
        try {
            $this->dbh->query('SELECT 1 FROM bluesky_posts LIMIT 1');
        } catch (PDOException) {
            $this->markTestSkipped('bluesky_posts doesn’t exist; run richmondsunlight.com\'s deploy/migrate-bluesky-posts.sql.');
        }

        return $this->dbh;
    }
}
