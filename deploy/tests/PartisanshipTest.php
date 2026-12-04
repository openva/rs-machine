<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use RsMachine\Partisanship;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * Tests for RsMachine\Partisanship: scoring legislators from whom they copatron bills with.
 */
class PartisanshipTest extends TestCase
{
    /** The session that the made-up bills are in. */
    private const SESSION = 250;

    public function testAMeasureIsTheShareOfTheMostCommonParty(): void
    {
        $this->assertSame(75, Partisanship::measure(['R' => 3, 'D' => 1]));
        $this->assertSame(100, Partisanship::measure(['R' => 4]));
    }

    public function testAMeasureOfMostlyDemocratsIsTurnedAround(): void
    {
        $this->assertSame(25, Partisanship::measure(['D' => 3, 'R' => 1]));
        $this->assertSame(0, Partisanship::measure(['D' => 4]));
    }

    public function testThoseOfUnknownPartyCountTowardTheTotal(): void
    {
        $this->assertSame(67, Partisanship::measure(['R' => 2, '' => 1]));
        $this->assertSame(33, Partisanship::measure(['D' => 2, '' => 1]));
    }

    public function testThereIsNoMeasureOfNobody(): void
    {
        $this->assertNull(Partisanship::measure([]));
        $this->assertNull(Partisanship::average([]));
        $this->assertSame(34, Partisanship::average([67, 0]));
    }

    public function testScoresCurrentAndPastTerms(): void
    {
        $dbh = self::database();
        try {
            // The copatron: a delegate, then a senator, both as a Democrat.
            $copatron = self::addPerson($dbh, 'zzcopatron');
            $house = self::addTerm($dbh, $copatron, 'house', 'D', '2010-01-13', '2019-01-08');
            $current = self::addTerm($dbh, $copatron, 'senate', 'D', '2020-01-08', null);

            // The chief patron: a Republican delegate, then a Democratic senator.
            $patron = self::addPerson($dbh, 'zzpatron');
            self::addTerm($dbh, $patron, 'house', 'R', '2010-01-13', '2015-12-31');
            self::addTerm($dbh, $patron, 'senate', 'D', '2016-01-13', null);

            // The copatron copatrons two of the patron's House bills and one of their Senate bills.
            foreach ([['hb9901', 'house', '2012-01-10'], ['hb9902', 'house', '2013-01-08'], ['sb9901', 'senate', '2020-01-07']] as [$number, $chamber, $date]) {
                $dbh->exec("INSERT INTO bills (number, session_id, chamber, chief_patron_id, date_introduced, date_created)
                    VALUES ('$number', " . self::SESSION . ", '$chamber', $patron, '$date', NOW())");
                $dbh->exec('INSERT INTO bills_copatrons (bill_id, legislator_id, date_created)
                    VALUES (' . (int) $dbh->lastInsertId() . ', ' . $copatron . ', NOW())');
            }

            // Each bill's patron is counted once, in the party they were then: two Republicans and
            // one Democrat (and not each of their terms, which would make it three of each). Nobody
            // copatrons the copatron's bills. And the copatrons of the bills they copatron are only
            // themselves, a Democrat each time.
            $this->assertEquals(
                [['R' => 2, 'D' => 1], [], ['D' => 3]],
                Partisanship::partyCounts($dbh, $copatron)
            );
            $this->assertSame(34, Partisanship::forPerson($dbh, $copatron));

            // Their current score goes on their current term, not on the term whose ID is their
            // person ID.
            $this->assertSame($current, Partisanship::currentTerms($dbh)[$copatron] ?? null);

            // Their House term is a past one, scored as it stood when it ended, before the Senate
            // bill: the chief patrons were two Republicans (100), and the copatrons only
            // themselves, a Democrat (0).
            $this->assertSame(
                [['term_id' => $house, 'person_id' => $copatron, 'through' => '2019-01-08']],
                Partisanship::pastTerms($dbh, $copatron)
            );
            $this->assertEquals(
                [['R' => 2], [], ['D' => 2]],
                Partisanship::partyCounts($dbh, $copatron, '2019-01-08')
            );
            $this->assertSame(50, Partisanship::forPerson($dbh, $copatron, '2019-01-08'));
        } finally {
            self::cleanUp($dbh);
        }
    }

    private static function database(): PDO
    {
        $dbh = @(new Database())->connect();
        if (!($dbh instanceof PDO)) {
            self::markTestSkipped('Database not available');
        }
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::cleanUp($dbh);

        return $dbh;
    }

    /**
     * A made-up person, with the next ID. (Not a chosen ID: a high one would raise the IDs that
     * people are given after it, which RepresentativesTableTest depends on.)
     */
    private static function addPerson(PDO $dbh, string $shortname): int
    {
        $dbh->exec("INSERT INTO people (shortname, name, name_formal, date_created)
            VALUES ('$shortname', 'Person, Test', 'Test Person', NOW())");

        return (int) $dbh->lastInsertId();
    }

    private static function addTerm(PDO $dbh, int $person, string $chamber, string $party, string $started, ?string $ended): int
    {
        $stmt = $dbh->prepare("INSERT INTO terms (person_id, name_formatted, lis_shortname, lis_id, chamber, party,
            district_id, date_started, date_ended, partisanship, date_created, date_modified)
            VALUES (?, 'Test Person', 'person', 1, ?, ?, 1, ?, ?, 0, NOW(), NOW())");
        $stmt->execute([$person, $chamber, $party, $started, $ended]);

        return (int) $dbh->lastInsertId();
    }

    private static function cleanUp(PDO $dbh): void
    {
        $people = 'SELECT id FROM people WHERE shortname IN ("zzcopatron", "zzpatron")';
        $dbh->exec('DELETE FROM bills_copatrons WHERE bill_id IN
            (SELECT id FROM bills WHERE session_id = ' . self::SESSION . ' AND chief_patron_id IN (' . $people . '))');
        $dbh->exec('DELETE FROM bills_copatrons WHERE legislator_id IN (' . $people . ')');
        $dbh->exec('DELETE FROM bills WHERE session_id = ' . self::SESSION . ' AND chief_patron_id IN (' . $people . ')');
        $dbh->exec('DELETE FROM terms WHERE person_id IN (' . $people . ')');
        $dbh->exec('DELETE FROM people WHERE shortname IN ("zzcopatron", "zzpatron")');
    }
}
