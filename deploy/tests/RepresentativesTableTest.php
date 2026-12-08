<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';
require_once __DIR__ . '/../../includes/class.Log.php';

/**
 * cron/representatives_table.php, which gives each legislator a row in representatives whose ID
 * is the person's ID.
 */
class RepresentativesTableTest extends TestCase
{
    private PDO $dbh;

    protected function setUp(): void
    {
        $dbh = @(new Database())->connect();
        if (!($dbh instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dbh = $dbh;
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        if (isset($this->dbh)) {
            $this->cleanUp();
        }
    }

    /**
     * Rows were given term IDs, some of which are other people's IDs. Here, each of two
     * legislators' rows has the other's person ID.
     */
    public function testEachRowGetsItsPersonsId(): void
    {
        $first = $this->person('zzrep1');
        $second = $this->person('zzrep2');
        $this->representative('zzrep1', $second);
        $this->representative('zzrep2', $first);

        $this->runScript();

        $this->assertSame(
            ['zzrep1' => $first, 'zzrep2' => $second],
            array_map('intval', $this->dbh->query('SELECT shortname, id FROM representatives
                WHERE shortname LIKE "zzrep%" ORDER BY shortname')->fetchAll(PDO::FETCH_KEY_PAIR))
        );
        $this->assertSame('Del. Test zzrep2', $this->dbh->query('SELECT name_formatted FROM representatives
            WHERE id = ' . $second)->fetchColumn(), 'Each row has its own person\'s term.');
    }

    /**
     * Every column comes from the person and their current term, even when an earlier term in the
     * other chamber has a higher ID (as when past service is added after the fact). A missing start
     * date becomes the date the term was created, and phone numbers are trimmed.
     */
    public function testEveryColumnComesFromThePersonAndTheirCurrentTerm(): void
    {
        $person_id = $this->insert('people', [
            'shortname' => 'zzrepfull',
            'name' => 'Doe, Jane',
            'name_formal' => 'Jane A. Doe',
            'birthday' => '1980-05-05 00:00:00',
            'race' => 'black',
            'sex' => 'female',
            'bio' => 'Test bio',
            'date_created' => '2023-12-31 08:00:00',
            'date_modified' => '2024-01-04 09:10:11',
        ]);
        $term = [
            'person_id' => $person_id,
            'name_formatted' => 'Del. Jane Doe',
            'lis_shortname' => 'JDoe',
            'lis_id' => 4321,
            'chamber' => 'house',
            'party' => 'D',
            'district_id' => 320,
            'date_started' => '0000-00-00',
            'date_ended' => '0000-00-00 00:00:00',
            'sbe_id' => 'SBE-XYZ',
            'email' => 'jane@example.com',
            'url' => 'https://example.com/profile',
            'rss_url' => 'https://example.com/rss',
            'place' => 'Midlothian',
            'partisanship' => 50,
            'phone_district' => ' 8045552222 ',
            'phone_richmond' => '8045559999',
            'address_district' => '123 Main Street, Midlothian, VA 55555',
            'address_richmond' => 'General Assembly Building',
            'date_created' => '2024-01-02 03:04:05',
            'date_modified' => '2024-01-05 06:07:08',
        ];
        $this->insert('terms', $term);
        $this->insert('terms', array_merge($term, [
            'name_formatted' => 'Sen. Jane Doe',
            'lis_id' => 99,
            'chamber' => 'senate',
            'date_started' => '2010-01-13',
            'date_ended' => '2012-01-11',
        ]));

        $this->runScriptInItsOwnProcess();

        $this->assertSame([
            'name_formal' => 'Jane A. Doe',
            'name' => 'Doe, Jane',
            'name_formatted' => 'Del. Jane Doe',
            'shortname' => 'zzrepfull',
            'lis_shortname' => 'JDoe',
            'chamber' => 'house',
            'district_id' => 320,
            'date_started' => '2024-01-02',
            'date_ended' => null,
            'party' => 'D',
            'bio' => 'Test bio',
            'birthday' => '1980-05-05',
            'race' => 'black',
            'sex' => 'female',
            'notes' => null,
            'phone_district' => '8045552222',
            'phone_richmond' => '8045559999',
            'address_district' => '123 Main Street, Midlothian, VA 55555',
            'address_richmond' => 'General Assembly Building',
            'email' => 'jane@example.com',
            'url' => 'https://example.com/profile',
            'rss_url' => 'https://example.com/rss',
            'twitter' => null,
            'sbe_id' => 'SBE-XYZ',
            'lis_id' => '4321',
            'place' => 'Midlothian',
            'contributions' => null,
            'partisanship' => null,
            'date_modified' => '2024-01-05 06:07:08',
            'date_created' => '2024-01-02 03:04:05',
        ], $this->representativeRow('zzrepfull', [
            'name_formal', 'name', 'name_formatted', 'shortname', 'lis_shortname', 'chamber',
            'district_id', 'date_started', 'date_ended', 'party', 'bio', 'birthday', 'race', 'sex',
            'notes', 'phone_district', 'phone_richmond', 'address_district', 'address_richmond',
            'email', 'url', 'rss_url', 'twitter', 'sbe_id', 'lis_id', 'place', 'contributions',
            'partisanship', 'date_modified', 'date_created',
        ]));
    }

    public function testARerunRefreshesExistingRows(): void
    {
        $this->person('zzreprerun');
        $this->runScriptInItsOwnProcess();
        $this->dbh->exec('UPDATE representatives SET name_formal = "Changed Name" WHERE shortname = "zzreprerun"');

        $this->runScriptInItsOwnProcess();

        $this->assertSame(['name_formal' => 'Legislator Test'], $this->representativeRow('zzreprerun', ['name_formal']));
    }

    /**
     * The script declares functions, so it can be required only once in a process.
     */
    private function runScriptInItsOwnProcess(): void
    {
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../cron/representatives_table.php') . ' 2>&1',
            $output,
            $status
        );
        $this->assertSame(0, $status, 'representatives_table.php failed: ' . implode("\n", $output));
    }

    /**
     * @param array<string,mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->dbh->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ')
            VALUES (:' . implode(', :', array_keys($row)) . ')')->execute($row);

        return (int) $this->dbh->lastInsertId();
    }

    /**
     * @param list<string> $columns
     * @return array<string,mixed>
     */
    private function representativeRow(string $shortname, array $columns): array
    {
        // Native types (integers as integers), so that the columns can be compared exactly. Only
        // for this statement: the connection is shared with the script, when it runs in-process.
        $statement = $this->dbh->prepare('SELECT ' . implode(', ', $columns) . ' FROM representatives
            WHERE shortname = :shortname', [PDO::ATTR_EMULATE_PREPARES => false]);
        $statement->execute([':shortname' => $shortname]);

        return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function runScript(): void
    {
        $log = new class extends Log {
            public function put($message, $level = 3)
            {
                return true;
            }
        };
        require __DIR__ . '/../../cron/representatives_table.php';
    }

    private function person(string $shortname): int
    {
        $this->dbh->prepare('INSERT INTO people (shortname, name, name_formal, date_created)
            VALUES (:shortname, "Test, Legislator", "Legislator Test", NOW())')->execute([':shortname' => $shortname]);
        $person_id = (int) $this->dbh->lastInsertId();
        $this->dbh->prepare('INSERT INTO terms
                (person_id, name_formatted, lis_shortname, lis_id, chamber, district_id, date_started,
                 partisanship, date_created, date_modified)
            VALUES (:person_id, :name_formatted, "test", 9999, "house", 1, "2026-01-14", 0, NOW(), NOW())')
            ->execute([':person_id' => $person_id, ':name_formatted' => 'Del. Test ' . $shortname]);

        return $person_id;
    }

    private function representative(string $shortname, int $id): void
    {
        $this->dbh->prepare('INSERT INTO representatives
                (id, name_formal, name, name_formatted, shortname, chamber, district_id, date_started, date_created)
            VALUES (:id, "Legislator Test", "Test, Legislator", "Old", :shortname, "house", 1, "2026-01-14", NOW())')
            ->execute([':id' => $id, ':shortname' => $shortname]);
    }

    private function cleanUp(): void
    {
        $this->dbh->exec('DELETE t FROM terms t JOIN people p ON p.id = t.person_id WHERE p.shortname LIKE "zzrep%"');
        $this->dbh->exec('DELETE FROM representatives WHERE shortname LIKE "zzrep%"');
        $this->dbh->exec('DELETE FROM people WHERE shortname LIKE "zzrep%"');
        // Moving rows' IDs works only while every ID is under 40,000 (the script moves them up by
        // that much and back), so new people mustn't get IDs past one some other test inserted.
        // Setting AUTO_INCREMENT to 1 resets it to just past the highest remaining ID.
        $this->dbh->exec('ALTER TABLE people AUTO_INCREMENT = 1');
        $this->dbh->exec('ALTER TABLE terms AUTO_INCREMENT = 1');
    }
}
