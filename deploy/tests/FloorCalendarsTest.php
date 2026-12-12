<?php

use PHPUnit\Framework\TestCase;
use RsMachine\FloorCalendars;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * FloorCalendars, which stores the bills on the chambers' floor calendars, here with the Senate's
 * calendar of February 10, 2026, abridged.
 */
class FloorCalendarsTest extends TestCase
{
    private const int SESSION_ID = 249;

    /** LIS legislation IDs of the calendar's bills, and the bills' IDs in a test's database. */
    private const array BILL_IDS = [100662 => 1, 98702 => 2, 99042 => 3, 98876 => 4, 99168 => 5];

    /**
     * Added to LIS legislation IDs in the tests that store bills, since bills.lis_id is unique,
     * and the test database can have the real bills.
     */
    private const int OFFSET = 5_000_000;

    private ?PDO $dbh = null;

    protected function tearDown(): void
    {
        if ($this->dbh !== null) {
            $this->cleanUp();
        }
    }

    public function testACalendarsBillsInOrder(): void
    {
        $rows = FloorCalendars::rows($this->calendar(), self::BILL_IDS)['rows'];

        $this->assertSame([1, 2, 3, 4, 5], array_column($rows, 'bill_id'));
        $this->assertSame([1, 2, 3, 4, 5], array_column($rows, 'sequence'));
        $this->assertSame([
            'date' => '2026-02-10',
            'chamber' => 'senate',
            'calendar_number' => 1,
            'bill_id' => 1,
            'category' => 'Senate Bills on Third Reading',
            'sequence' => 1,
        ], $rows[0]);
        $this->assertSame('Senate Bills on Second Reading', $rows[3]['category']);
    }

    /**
     * Categories and their bills are ordered by their Sequence, whatever order LIS lists them in.
     */
    public function testOrderedBySequence(): void
    {
        $calendar = $this->calendar();
        $calendar['CalendarCategories'] = array_reverse($calendar['CalendarCategories']);
        $calendar['CalendarCategories'][0]['Agendas'] = array_reverse($calendar['CalendarCategories'][0]['Agendas']);

        $rows = FloorCalendars::rows($calendar, self::BILL_IDS)['rows'];

        $this->assertSame([1, 2, 3, 4, 5], array_column($rows, 'bill_id'));
    }

    public function testABillNotInTheDatabaseIsReported(): void
    {
        $billIds = self::BILL_IDS;
        unset($billIds[98702]);

        $result = FloorCalendars::rows($this->calendar(), $billIds);

        $this->assertSame([1, 3, 4, 5], array_column($result['rows'], 'bill_id'));
        $this->assertSame(['SB85'], $result['unknown']);
    }

    public function testHiddenAndInactiveItemsAreLeftOut(): void
    {
        $calendar = $this->calendar();
        $calendar['CalendarCategories'][1]['Agendas'][0]['IsHidden'] = true;
        $calendar['CalendarCategories'][1]['Agendas'][1]['IsActive'] = false;

        $rows = FloorCalendars::rows($calendar, self::BILL_IDS)['rows'];

        $this->assertSame([3, 4, 5], array_column($rows, 'bill_id'));
    }

    /**
     * A bill can be listed in two categories, but only once in each.
     */
    public function testABillInTwoCategoriesIsListedInBoth(): void
    {
        $calendar = $this->calendar();
        $again = $calendar['CalendarCategories'][1]['Agendas'][0];
        $again['Sequence'] = 3;
        $calendar['CalendarCategories'][2]['Agendas'][] = $again;
        $calendar['CalendarCategories'][2]['Agendas'][] = $again;

        $rows = FloorCalendars::rows($calendar, self::BILL_IDS)['rows'];

        $this->assertSame([1, 2, 3, 4, 5, 1], array_column($rows, 'bill_id'));
    }

    public function testOnlyPublicCalendarsFromToday(): void
    {
        $list = [
            ['CalendarID' => 1, 'CalendarDate' => '2026-02-09T00:00:00', 'IsPublic' => true],
            ['CalendarID' => 2, 'CalendarDate' => '2026-02-10T11:00:00', 'IsPublic' => true],
            ['CalendarID' => 3, 'CalendarDate' => '2026-02-11T00:00:00', 'IsPublic' => false],
            ['CalendarID' => 4, 'CalendarDate' => '2026-02-12T00:00:00', 'IsPublic' => true],
            ['CalendarID' => 5, 'CalendarDate' => '', 'IsPublic' => true],
        ];

        $this->assertSame([2, 4], array_column(FloorCalendars::upcoming($list, '2026-02-10'), 'CalendarID'));
    }

    public function testStoringReplacesTheCalendarsFromTodayOn(): void
    {
        $dbh = $this->database();
        $billIds = $this->bills();
        $this->store('2026-02-09', $billIds[100662 + self::OFFSET]);
        $this->store('2026-02-10', $billIds[100662 + self::OFFSET]);
        $this->store('2026-02-12', $billIds[99168 + self::OFFSET]);

        $result = FloorCalendars::apply($dbh, self::SESSION_ID, [$this->calendar(self::OFFSET)], '2026-02-10');

        $this->assertSame(['calendars' => 1, 'bills' => 5, 'unknown' => []], $result);
        $stored = $dbh->query('SELECT date, COUNT(*) FROM calendars WHERE session_id = ' . self::SESSION_ID
            . ' GROUP BY date ORDER BY date')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame(['2026-02-09' => 1, '2026-02-10' => 5], array_map(intval(...), $stored));
    }

    public function testNoCalendarsClearsThoseFromTodayOn(): void
    {
        $dbh = $this->database();
        $billIds = $this->bills();
        $this->store('2026-02-10', $billIds[100662 + self::OFFSET]);

        FloorCalendars::apply($dbh, self::SESSION_ID, [], '2026-02-10');

        $this->assertSame(0, (int) $dbh->query('SELECT COUNT(*) FROM calendars WHERE session_id = '
            . self::SESSION_ID)->fetchColumn());
    }

    /**
     * @param int $offset Added to each bill's LIS legislation ID.
     * @return array<string,mixed>
     */
    private function calendar(int $offset = 0): array
    {
        $json = json_decode(
            (string) file_get_contents(__DIR__ . '/data/floor-calendar-senate-2026-02-10.json'),
            true
        );
        $calendar = $json['Calendars'][0];
        foreach ($calendar['CalendarCategories'] as &$category) {
            foreach ($category['Agendas'] as &$agenda) {
                if (isset($agenda['LegislationID'])) {
                    $agenda['LegislationID'] += $offset;
                }
            }
        }

        return $calendar;
    }

    private function database(): PDO
    {
        $dbh = @new Database()->connect();
        if (!($dbh instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dbh = $dbh;
        $this->cleanUp();

        return $dbh;
    }

    /** @return array<int,int> The calendar's bills' IDs, by LIS legislation ID (with OFFSET). */
    private function bills(): array
    {
        $insert = $this->dbh->prepare('INSERT INTO bills (number, session_id, chamber, chief_patron_id, lis_id,
                date_created)
            VALUES (:number, :session_id, "senate", 1, :lis_id, NOW())');
        $ids = [];
        foreach (array_keys(self::BILL_IDS) as $i => $lis_id) {
            $lis_id += self::OFFSET;
            $insert->execute([':number' => 'sb' . (9000 + $i), ':session_id' => self::SESSION_ID, ':lis_id' => $lis_id]);
            $ids[$lis_id] = (int) $this->dbh->lastInsertId();
        }

        return $ids;
    }

    private function store(string $date, int $bill_id): void
    {
        $this->dbh->prepare('INSERT INTO calendars (session_id, date, chamber, calendar_number, bill_id,
                category, sequence, date_created)
            VALUES (:session_id, :date, "senate", 1, :bill_id, NULL, 1, NOW())')
            ->execute([':session_id' => self::SESSION_ID, ':date' => $date, ':bill_id' => $bill_id]);
    }

    private function cleanUp(): void
    {
        $this->dbh->exec('DELETE FROM calendars WHERE session_id = ' . self::SESSION_ID);
        $this->dbh->exec('DELETE FROM bills WHERE session_id = ' . self::SESSION_ID);
    }
}
