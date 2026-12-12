<?php

use PHPUnit\Framework\TestCase;
use RsMachine\HistoryRefresh;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * HistoryRefresh::onTodaysAgenda() and onTodaysCalendars(), the bills being acted on in committee
 * and on the floor today, whose histories history.php refetches every 20 and 30 minutes.
 */
class HistoryRefreshAgendaTest extends TestCase
{
    private const int SESSION_ID = 249;
    private const string TODAY = '2026-02-10';

    private PDO $dbh;

    protected function setUp(): void
    {
        $dbh = @new Database()->connect();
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

    public function testBillsOnTodaysSenateDocket(): void
    {
        $committee = $this->committee('senate');
        $this->docket(self::TODAY, $committee, $this->bill(990001, 'in committee'));
        $this->docket('2026-02-11', $committee, $this->bill(990002, 'in committee'));

        $this->assertSame([990001], $this->agenda());
    }

    /**
     * A bill on a docket is taken up whatever its status says.
     */
    public function testDocketedBillsWhateverTheirStatus(): void
    {
        $committee = $this->committee('senate');
        $this->docket(self::TODAY, $committee, $this->bill(990001, 'passed house'));

        $this->assertSame([990001], $this->agenda());
    }

    public function testBillsAwaitingAHouseCommitteeThatMeetsToday(): void
    {
        $meets = $this->committee('house');
        $doesNot = $this->committee('house');
        $this->meeting(self::TODAY, $meets);
        $this->meeting('2026-02-11', $doesNot);
        $this->bill(990001, 'in committee', $meets);
        $this->bill(990002, 'in subcommittee', $meets);
        $this->bill(990003, 'in committee', $doesNot);

        $this->assertSame([990001, 990002], $this->agenda());
    }

    /**
     * Bills that have left the committee, and those failed in it, aren't awaiting it.
     */
    public function testNotBillsThatHaveLeftTheCommittee(): void
    {
        $committee = $this->committee('house');
        $this->meeting(self::TODAY, $committee);
        $this->bill(990001, 'passed committee', $committee);
        $this->bill(990002, 'failed committee', $committee);
        $this->bill(990003, 'passed house', $committee);

        $this->assertSame([990001], $this->agenda());
    }

    /**
     * A subcommittee's meeting is stored under the subcommittee, but bills belong to the full
     * committee.
     */
    public function testASubcommitteesMeetingCountsForItsCommitteesBills(): void
    {
        $committee = $this->committee('house');
        $this->meeting(self::TODAY, $this->committee('house', $committee));
        $this->bill(990001, 'in subcommittee', $committee);

        $this->assertSame([990001], $this->agenda());
    }

    /**
     * The Senate has dockets, which are more precise.
     */
    public function testNotBillsAwaitingASenateCommitteeThatMeetsToday(): void
    {
        $committee = $this->committee('senate');
        $this->meeting(self::TODAY, $committee);
        $this->bill(990001, 'in committee', $committee);

        $this->assertSame([], $this->agenda());
    }

    public function testEachBillOnce(): void
    {
        $house = $this->committee('house');
        $senate = $this->committee('senate');
        $this->meeting(self::TODAY, $house);
        $this->meeting(self::TODAY, $this->committee('house', $house));
        $bill = $this->bill(990001, 'in committee', $house);
        $this->docket(self::TODAY, $senate, $bill);

        $this->assertSame([990001], $this->agenda());
    }

    public function testBillsOnTodaysFloorCalendars(): void
    {
        $today = $this->bill(990001, 'passed house');
        $tomorrow = $this->bill(990002, 'passed house');
        foreach ([[self::TODAY, $today], ['2026-02-11', $tomorrow], [self::TODAY, $today]] as [$date, $bill]) {
            $this->dbh->prepare('INSERT INTO calendars (session_id, date, chamber, calendar_number, bill_id,
                    category, sequence, date_created)
                VALUES (:session_id, :date, "house", 1, :bill, NULL, 1, NOW())')
                ->execute([':session_id' => self::SESSION_ID, ':date' => $date, ':bill' => $bill]);
        }

        $this->assertSame(
            [990001],
            HistoryRefresh::onTodaysCalendars($this->dbh, self::SESSION_ID, self::TODAY)
        );
    }

    /** @return int[] */
    private function agenda(): array
    {
        $agenda = HistoryRefresh::onTodaysAgenda($this->dbh, self::SESSION_ID, self::TODAY);
        sort($agenda);

        return $agenda;
    }

    private function committee(string $chamber, ?int $parent = null): int
    {
        $this->dbh->prepare('INSERT INTO committees (name, chamber, parent_id, date_created)
            VALUES ("History Refresh Test", :chamber, :parent, NOW())')
            ->execute([':chamber' => $chamber, ':parent' => $parent]);
        return (int) $this->dbh->lastInsertId();
    }

    private function bill(int $lis_id, string $status, ?int $committee = null): int
    {
        $this->dbh->prepare('INSERT INTO bills (number, session_id, chamber, chief_patron_id, lis_id,
                status, last_committee_id, date_created)
            VALUES (:number, :session_id, "house", 1, :lis_id, :status, :committee, NOW())')
            ->execute([
                ':number' => 'hb' . ($lis_id - 990000),
                ':session_id' => self::SESSION_ID,
                ':lis_id' => $lis_id,
                ':status' => $status,
                ':committee' => $committee,
            ]);

        return (int) $this->dbh->lastInsertId();
    }

    private function docket(string $date, int $committee, int $bill): void
    {
        $this->dbh->prepare('INSERT INTO dockets (date, committee_id, bill_id, date_created)
            VALUES (:date, :committee, :bill, NOW())')
            ->execute([':date' => $date, ':committee' => $committee, ':bill' => $bill]);
    }

    private function meeting(string $date, int $committee): void
    {
        $this->dbh->prepare('INSERT INTO meetings (committee_id, date, description, location, session_id,
                date_created)
            VALUES (:committee, :date, "History Refresh Test", "", :session_id, NOW())')
            ->execute([':committee' => $committee, ':date' => $date, ':session_id' => self::SESSION_ID]);
    }

    private function cleanUp(): void
    {
        $this->dbh->exec('DELETE FROM dockets WHERE bill_id IN
            (SELECT id FROM bills WHERE session_id = ' . self::SESSION_ID . ')');
        $this->dbh->exec('DELETE FROM meetings WHERE session_id = ' . self::SESSION_ID);
        $this->dbh->exec('DELETE FROM calendars WHERE session_id = ' . self::SESSION_ID);
        $this->dbh->exec('DELETE FROM bills WHERE session_id = ' . self::SESSION_ID);
        $this->dbh->exec('DELETE FROM committees WHERE name = "History Refresh Test"');
    }
}
