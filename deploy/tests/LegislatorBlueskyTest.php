<?php

use PHPUnit\Framework\TestCase;
use RsMachine\LegislatorBluesky;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';

/**
 * LegislatorBluesky, against the database: which accounts it stores, and which it only logs. What
 * each website says is given (a BlueskyAccounts whose from_website() returns it), so nothing goes
 * to the network; BlueskyAccounts' own tests are in richmondsunlight.com.
 */
class LegislatorBlueskyTest extends TestCase
{
    /** IDs well above any real person or term. */
    private const int PERSON_ID = 65100;
    private const int OTHER_PERSON_ID = 65101;
    private const int TERM_ID = 65100;
    private const array SHORTNAMES = ['zzbskytest', 'zzbskyother'];
    private const string URL = 'https://www.janetestdoe.com/';

    private PDO $pdo;
    private array $logged = [];

    protected function setUp(): void
    {
        if (!class_exists('BlueskyAccounts')) {
            $this->markTestSkipped('includes/class.BlueskyAccounts.php is missing.');
        }
        try {
            $pdo = new Database()->connect();
        } catch (Throwable) {
            $pdo = false;
        }
        if (!$pdo instanceof PDO) {
            $this->markTestSkipped('No database connection is available.');
        }
        $this->pdo = $pdo;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($this->pdo->query('SHOW COLUMNS FROM people LIKE "bluesky"')->rowCount() === 0) {
            $this->markTestSkipped('people.bluesky doesn’t exist in this database.');
        }
        $this->cleanUp();
        $this->insertPerson(self::PERSON_ID, self::SHORTNAMES[0], null);
        $this->pdo->prepare(
            'INSERT INTO terms (id, person_id, name_formatted, lis_shortname, lis_id, chamber, party,
                district_id, partisanship, url, date_started, date_created, date_modified)
            VALUES (?, ?, "Del. Jane Testdoe (D-Test)", "testdoe", 65100, "house", "D", 1, 0, ?,
                "2024-01-10", NOW(), NOW())'
        )->execute([self::TERM_ID, self::PERSON_ID, self::URL]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->cleanUp();
        }
    }

    private function cleanUp(): void
    {
        $this->pdo->exec('DELETE FROM terms WHERE id = ' . self::TERM_ID);
        $this->pdo->prepare('DELETE FROM people WHERE shortname IN (?, ?)')->execute(self::SHORTNAMES);
        // The fixtures' high IDs advance the counters, and the ID columns top out at 65535.
        $this->pdo->exec('ALTER TABLE people AUTO_INCREMENT = 1');
        $this->pdo->exec('ALTER TABLE terms AUTO_INCREMENT = 1');
    }

    private function insertPerson(int $id, string $shortname, ?string $bluesky): void
    {
        $this->pdo->prepare(
            'INSERT INTO people (id, shortname, name, name_formal, bluesky, date_created)
            VALUES (?, ?, "Testdoe, Jane", "Jane Q. Testdoe", ?, NOW())'
        )->execute([$id, $shortname, $bluesky]);
    }

    private function stored(): ?string
    {
        $stmt = $this->pdo->prepare('SELECT bluesky FROM people WHERE id = ?');
        $stmt->execute([self::PERSON_ID]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : $value;
    }

    /**
     * The checker, with a website that says $result (from_website()'s), and a log kept in $logged.
     * $seen gets the legislator that from_website() was given.
     */
    private function checker(array $result, ?array &$seen = null): LegislatorBluesky
    {
        $bluesky = new class ($result, $seen) extends BlueskyAccounts {
            public function __construct(private readonly array $result, private ?array &$seen)
            {
                parent::__construct(0);
            }

            public function from_website(array $legislator): array
            {
                $this->seen = $legislator;
                return $this->result + ['handle' => null, 'problem' => null, 'linked' => []];
            }

            protected function get(string $url): ?string
            {
                throw new RuntimeException('No requests in tests: ' . $url);
            }
        };
        $log = new class ($this->logged) extends Log {
            public function __construct(private array &$logged)
            {
            }

            public function put($message, $level = 3)
            {
                $this->logged[] = [$level, $message];
                return true;
            }
        };
        return new LegislatorBluesky($this->pdo, $bluesky, $log);
    }

    public function testAnAccountItsWebsiteNamesIsAddedAndLogged(): void
    {
        $seen = null;
        $this->assertSame('janetestdoe.bsky.social', $this->checker(['handle' => 'janetestdoe.bsky.social'], $seen)->check(self::TERM_ID));
        $this->assertSame('janetestdoe.bsky.social', $this->stored());
        $this->assertSame(self::URL, $seen['url']);
        $this->assertSame('Testdoe, Jane', $seen['name']);
        $this->assertSame('Del. Jane Testdoe (D-Test)', $seen['name_formatted']);
        $this->assertSame(5, $this->logged[0][0]);
        $this->assertStringContainsString('Added the Bluesky account janetestdoe.bsky.social for Del. Jane Testdoe', $this->logged[0][1]);
    }

    public function testAStoredAccountIsNeverChanged(): void
    {
        $this->pdo->exec('UPDATE people SET bluesky = "jane.example.org" WHERE id = ' . self::PERSON_ID);
        $this->assertNull($this->checker(['handle' => 'someoneelse.bsky.social'])->check(self::TERM_ID));
        $this->assertSame('jane.example.org', $this->stored());
        $this->assertStringContainsString('but we have jane.example.org, which wasn’t changed', $this->logged[0][1]);

        // The same account, differently capitalized, is no news.
        $this->logged = [];
        $this->assertNull($this->checker(['handle' => 'Jane.Example.org'])->check(self::TERM_ID));
        $this->assertSame([], $this->logged);
    }

    public function testAnotherPersonsAccountIsntAdded(): void
    {
        $this->insertPerson(self::OTHER_PERSON_ID, self::SHORTNAMES[1], 'shared.bsky.social');
        $this->assertNull($this->checker(['handle' => 'shared.bsky.social'])->check(self::TERM_ID));
        $this->assertNull($this->stored());
        $this->assertStringContainsString('that’s zzbskyother’s', $this->logged[0][1]);
    }

    public function testAProblemIsLoggedAndNothingIsAdded(): void
    {
        $this->assertNull($this->checker(['problem' => 'it links to 2 accounts: a.bsky.social, b.bsky.social'])->check(self::TERM_ID));
        $this->assertNull($this->stored());
        $this->assertSame(4, $this->logged[0][0]);
        $this->assertStringContainsString('No Bluesky account was taken from the website of Del. Jane Testdoe (D-Test) (https://www.janetestdoe.com/): it links to 2 accounts', $this->logged[0][1]);
    }

    public function testNothingFoundIsQuiet(): void
    {
        $this->assertNull($this->checker([])->check(self::TERM_ID));
        $this->assertNull($this->stored());
        $this->assertSame([], $this->logged);
    }

    public function testALegislatorWithoutAWebsiteIsntChecked(): void
    {
        $this->pdo->exec('UPDATE terms SET url = NULL WHERE id = ' . self::TERM_ID);
        $seen = null;
        $this->assertNull($this->checker(['handle' => 'janetestdoe.bsky.social'], $seen)->check(self::TERM_ID));
        $this->assertNull($seen, 'The website wasn’t read.');
        $this->assertNull($this->stored());

        // Nor a term that doesn't exist.
        $this->assertNull($this->checker(['handle' => 'janetestdoe.bsky.social'])->check(1));
    }
}
