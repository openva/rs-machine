<?php

use PHPUnit\Framework\TestCase;
use RsMachine\HouseDockets;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * HouseDockets, which stores the House's committees' dockets from the agendas on its website,
 * here with the agendas of a House Counties, Cities and Towns subcommittee on February 5, 2026,
 * and of House Appropriations on December 17, 2026, which lists no bills, both abridged.
 */
class HouseDocketsTest extends TestCase
{
    private const int SESSION_ID = 249;
    private const string FROM = '2026-02-05';
    private const string THROUGH = '2026-02-11';

    /** Committee IDs by LIS committee number, as HouseDockets::committees() gives them. */
    private const array COMMITTEES = ['numbers' => ['H07' => 10, 'H07003' => 11, 'S01' => 12], 'names' => []];

    private ?PDO $dbh = null;

    protected function tearDown(): void
    {
        if ($this->dbh !== null) {
            $this->cleanUp();
        }
    }

    public function testAnAgendasBillsInOrder(): void
    {
        $this->assertSame(
            ['hb778', 'hb914', 'hb985', 'hb1021', 'hb1122', 'hb1394', 'hb1430'],
            HouseDockets::bills($this->page('house-agenda-5378.html'), '261')
        );
    }

    public function testAnotherSessionsBillsAreLeftOut(): void
    {
        $this->assertSame([], HouseDockets::bills($this->page('house-agenda-5378.html'), '271'));
    }

    public function testAnAgendaWithoutBills(): void
    {
        $this->assertSame([], HouseDockets::bills($this->page('house-agenda-5744.html'), '271'));
    }

    public function testAPageThatIsntAnAgenda(): void
    {
        $this->assertNull(HouseDockets::bills('<html><body><h1>Not Found</h1></body></html>', '261'));
    }

    /**
     * If the website lists bills, but not in tables of them, it's changed, and the docket can't be
     * known.
     */
    public function testBillsOutsideTheTablesOfThem(): void
    {
        $html = str_replace('>Bill(s)<', '>Legislation<', $this->page('house-agenda-5378.html'));

        $this->assertNull(HouseDockets::bills($html, '261'));
    }

    public function testTheHousesAgendasInTheSchedule(): void
    {
        $found = HouseDockets::agendas([
            $this->schedule('H07003', '2026-02-05', 5378),
            $this->schedule('H07', '2026-02-11', 5390),
            $this->schedule('H07', '2026-02-12', 5391),
            $this->schedule('H07', '2026-02-04', 5370),
            $this->schedule('S01', '2026-02-05', 5380),
            ['IsCancelled' => true] + $this->schedule('H07', '2026-02-06', 5381),
            ['Description' => 'Immediately upon adjournment'] + $this->schedule('H07', '2026-02-06', 0),
        ], self::COMMITTEES, self::FROM, self::THROUGH);

        $this->assertSame([
            ['agenda' => 5378, 'date' => '2026-02-05', 'committee_id' => 11],
            ['agenda' => 5390, 'date' => '2026-02-11', 'committee_id' => 10],
        ], $found['agendas']);
        $this->assertSame([], $found['unmatched']);
    }

    public function testAgendasOfCommitteesWeDontHaveAreReported(): void
    {
        $found = HouseDockets::agendas([$this->schedule('H99', '2026-02-05', 5378)], self::COMMITTEES, self::FROM, self::THROUGH);

        $this->assertSame([], $found['agendas']);
        $this->assertSame(['House Test Committee'], $found['unmatched']);
    }

    /**
     * The House's stored dockets for those days are replaced; the Senate's, and other days', are
     * left alone.
     */
    public function testStoringAgendas(): void
    {
        $this->connect();
        $house = $this->committee('house');
        $sub = $this->committee('house', $house);
        $senate = $this->committee('senate');
        [$hb1, $hb2, $hb3] = [$this->bill('hb1'), $this->bill('hb2'), $this->bill('hb3')];
        $this->docket(self::FROM, $house, $hb3);
        $this->docket(self::FROM, $senate, $hb3);
        $this->docket('2026-02-04', $house, $hb3);

        $stored = HouseDockets::apply($this->dbh, self::SESSION_ID, [
            ['agenda' => 1, 'date' => self::FROM, 'committee_id' => $house, 'bills' => ['hb1', 'hb2', 'hb99']],
            ['agenda' => 2, 'date' => self::FROM, 'committee_id' => $sub, 'bills' => ['hb2']],
        ], self::FROM, self::THROUGH);

        $this->assertSame(['agendas' => 2, 'bills' => 2, 'kept' => 0, 'unknown' => ['HB99']], $stored);
        $this->assertSame([
            ['2026-02-04', $house, $hb3],
            [self::FROM, $house, $hb1],
            [self::FROM, $house, $hb2],
            [self::FROM, $sub, $hb2],
            [self::FROM, $senate, $hb3],
        ], $this->dockets());
    }

    /**
     * An agenda that couldn't be read keeps its committee's stored docket for that day.
     */
    public function testAnAgendaThatCouldntBeReadKeepsItsDocket(): void
    {
        $this->connect();
        $house = $this->committee('house');
        $other = $this->committee('house');
        [$hb1, $hb2] = [$this->bill('hb1'), $this->bill('hb2')];
        $this->docket(self::FROM, $house, $hb1);
        $this->docket(self::FROM, $other, $hb1);

        $stored = HouseDockets::apply($this->dbh, self::SESSION_ID, [
            ['agenda' => 1, 'date' => self::FROM, 'committee_id' => $house, 'bills' => null],
            ['agenda' => 2, 'date' => self::FROM, 'committee_id' => $other, 'bills' => ['hb2']],
        ], self::FROM, self::THROUGH);

        $this->assertSame(1, $stored['kept']);
        $this->assertSame([[self::FROM, $house, $hb1], [self::FROM, $other, $hb2]], $this->dockets());
    }

    private function page(string $file): string
    {
        return (string) file_get_contents(__DIR__ . '/data/' . $file);
    }

    /** @return array<string,mixed> An entry of LIS's schedule, as GetScheduleListAsync gives it. */
    private function schedule(string $committee, string $date, int $agenda): array
    {
        return [
            'OwnerName'       => ($committee[0] === 'H' ? 'House' : 'Senate') . ' Test Committee',
            'CommitteeNumber' => $committee,
            'Description'     => '<a href="https://house.vga.virginia.gov/committees/H24001/agendas/' . $agenda
                . '">(Agenda)</a>' . "\n" . '<a href="https://house.vga.virginia.gov/now_playing">(View Meeting)</a>',
            'ScheduleType'    => 'Committee',
            'ScheduleDate'    => $date . 'T12:00:00',
            'ScheduleTime'    => '7:30 AM',
            'IsCancelled'     => false,
            'IsPublic'        => true,
        ];
    }

    private function connect(): void
    {
        $dbh = @new Database()->connect();
        if (!($dbh instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dbh = $dbh;
        $this->cleanUp();
    }

    private function committee(string $chamber, ?int $parent = null): int
    {
        $this->dbh->prepare('INSERT INTO committees (name, chamber, parent_id, date_created)
            VALUES ("House Dockets Test", :chamber, :parent, NOW())')
            ->execute([':chamber' => $chamber, ':parent' => $parent]);

        return (int) $this->dbh->lastInsertId();
    }

    private function bill(string $number): int
    {
        $this->dbh->prepare('INSERT INTO bills (number, session_id, chamber, chief_patron_id, date_created)
            VALUES (:number, :session_id, "house", 1, NOW())')
            ->execute([':number' => $number, ':session_id' => self::SESSION_ID]);

        return (int) $this->dbh->lastInsertId();
    }

    private function docket(string $date, int $committee, int $bill): void
    {
        $this->dbh->prepare('INSERT INTO dockets (date, committee_id, bill_id, date_created)
            VALUES (:date, :committee, :bill, NOW())')
            ->execute([':date' => $date, ':committee' => $committee, ':bill' => $bill]);
    }

    /** @return list<array{string,int,int}> The test's dockets: date, committee and bill. */
    private function dockets(): array
    {
        $rows = $this->dbh->query('SELECT dockets.date, dockets.committee_id, dockets.bill_id
            FROM dockets
            JOIN committees ON committees.id = dockets.committee_id
            WHERE committees.name = "House Dockets Test"
            ORDER BY dockets.date, dockets.committee_id, dockets.bill_id')->fetchAll(PDO::FETCH_NUM);

        return array_map(static fn($row) => [$row[0], (int) $row[1], (int) $row[2]], $rows);
    }

    private function cleanUp(): void
    {
        $this->dbh->exec('DELETE dockets FROM dockets JOIN committees ON committees.id = dockets.committee_id
            WHERE committees.name = "House Dockets Test"');
        $this->dbh->exec('DELETE FROM bills WHERE session_id = ' . self::SESSION_ID);
        $this->dbh->exec('DELETE FROM committees WHERE name = "House Dockets Test"');
    }
}
