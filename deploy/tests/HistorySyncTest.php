<?php

use PHPUnit\Framework\TestCase;
use RsMachine\HistorySync;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * Making a finished session's bill histories match LIS's API, here as SB230 (2016)'s and HB1661
 * (2007)'s would.
 */
class HistorySyncTest extends TestCase
{
    /** A bill ID that no real bill has: the largest a mediumint holds, but two. */
    private const BILL_ID = 16777213;
    private const SESSION_ID = 248;

    private ?PDO $dbh = null;

    protected function tearDown(): void
    {
        $this->dbh?->exec('DELETE FROM bills_status WHERE bill_id = ' . self::BILL_ID);
    }

    public function testMatchingEntriesAreKeptWithLisWording(): void
    {
        $plan = HistorySync::plan([
            $this->row(1, 'Referred to Committee on Finance', '2016-01-06 00:00:00', 'in committee'),
            $this->row(2, 'Constitutional reading dispensed', '2016-01-27 00:00:00'),
            $this->row(3, 'G Approved by Governor-Chapter 676 (effective 7/1/16)', '2016-04-01 00:00:00', 'signed by governor'),
            $this->row(4, 'Subcommittee recommends reporting with amendment(s) (9-Y 0-N)', '2016-02-17 00:00:00'),
        ], [
            $this->lis('Referred to Committee on Finance', '2016-01-06T00:00:00'),
            $this->lis('Constitutional reading dispensed (on 1st reading)', '2016-01-27 00:00:00'),
            $this->lis('Approved by Governor-Chapter 676 (effective 7/1/16)', '2016-04-01 00:00:00'),
            $this->lis('Subcommittee recommends reporting with amendment(s)  (9-Y 0-N)', '2016-02-17 00:00:00'),
        ]);

        $this->assertSame([2], $plan['delete']);
        $this->assertSame([
            3 => ['status' => 'Approved by Governor-Chapter 676 (effective 7/1/16)', 'translation' => null],
            4 => ['status' => 'Subcommittee recommends reporting with amendment(s)  (9-Y 0-N)'],
        ], $plan['update']);
        $this->assertSame(['Constitutional reading dispensed (on 1st reading)'], array_column($plan['insert'], 'status'));
    }

    public function testWhatLisLacksIsRemovedAndWhatWeLackIsAdded(): void
    {
        $plan = HistorySync::plan([
            $this->row(1, 'Committee', '2006-12-05 00:00:00', 'in committee'),
            $this->row(2, 'Referred to Committee for Courts of Justice', '2006-12-05 00:00:00', 'in committee'),
            $this->row(3, 'Referred to Committee for Courts of Justice', '2006-12-05 00:00:00', null, '2026-12-01 00:00:00'),
        ], [
            $this->lis('Referred to Committee for Courts of Justice', '2006-12-05 00:00:00'),
            $this->lis('Left in Courts of Justice', '2007-02-06 00:00:00', 'house'),
            $this->lis('left in Courts of Justice', '2007-02-06 00:00:00'),
        ]);

        $this->assertSame([1, 3], $plan['delete']);
        $this->assertSame([], $plan['update']);
        $this->assertSame([['status' => 'Left in Courts of Justice', 'date' => '2007-02-06 00:00:00',
            'chamber' => 'house', 'lis_vote_id' => null]], $plan['insert']);
    }

    public function testATimeIsTakenButNotMidnight(): void
    {
        $plan = HistorySync::plan([
            $this->row(1, 'Passed Senate (40-Y 0-N)', '2025-01-28 00:00:00'),
            $this->row(2, 'Reported from Finance', '2025-01-20 14:30:00'),
        ], [
            $this->lis('Passed Senate (40-Y 0-N)', '2025-01-28T12:01:00.123', 'senate', '1234'),
            $this->lis('Reported from Finance', '2025-01-20 00:00:00'),
        ]);

        $this->assertSame([1 => ['date' => '2025-01-28 12:01:00', 'chamber' => 'senate', 'lis_vote_id' => '1234']],
            $plan['update']);
        $this->assertSame([], $plan['delete']);
    }

    public function testNothingIsChangedWhenLisListsNothing(): void
    {
        $this->assertSame(['rows' => [], 'delete' => [], 'update' => [], 'insert' => []],
            HistorySync::plan([$this->row(1, 'Committee', '2006-12-05 00:00:00')], []));
    }

    /**
     * HB2605 (2007): a day's entries, all at midnight, are written again in LIS's order, so that
     * the one added doesn't sort after the rest.
     */
    public function testAChangedHistoryIsWrittenAgainInLisOrder(): void
    {
        $dbh = $this->database();
        $this->insert('Committee', '2007-02-19 00:00:00', 'in committee');
        $this->insert('Rereferred to Courts of Justice', '2007-02-19 00:00:00', 'in committee');
        $this->insert('Failed to report (defeated) in Courts of Justice (6-Y 8-N)', '2007-02-19 00:00:00', 'failed committee');
        $this->insert('G Approved by Governor', '2007-03-20 00:00:00', 'signed by governor');
        $stmt = $dbh->prepare('SELECT id, status, date, translation, chamber, lis_vote_id, date_created
            FROM bills_status WHERE bill_id = ?');
        $stmt->execute([self::BILL_ID]);

        HistorySync::apply($dbh, self::BILL_ID, self::SESSION_ID, HistorySync::plan($stmt->fetchAll(PDO::FETCH_ASSOC), [
            $this->lis('Rereferred from Commerce and Labor (15-Y 0-N)', '2007-02-19 00:00:00', 'house'),
            $this->lis('Rereferred to Courts of Justice', '2007-02-19 00:00:00'),
            $this->lis('Failed to report (defeated) in Courts of Justice (6-Y 8-N)', '2007-02-19 00:00:00'),
            $this->lis('Approved by Governor', '2007-03-20 00:00:00'),
        ]));

        $rows = $dbh->query('SELECT status, translation, chamber, date_created FROM bills_status
            WHERE bill_id = ' . self::BILL_ID . ' ORDER BY date, id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([
            'Rereferred from Commerce and Labor (15-Y 0-N)',
            'Rereferred to Courts of Justice',
            'Failed to report (defeated) in Courts of Justice (6-Y 8-N)',
            'Approved by Governor',
        ], array_column($rows, 'status'));
        $this->assertSame([null, 'in committee', 'failed committee', null], array_column($rows, 'translation'));
        $this->assertSame('house', $rows[0]['chamber']);
        $this->assertNotSame('2007-03-21 02:00:00', $rows[0]['date_created']);
        $this->assertSame(['2007-03-21 02:00:00'], array_values(array_unique(array_column(array_slice($rows, 1), 'date_created'))));
    }

    public function testAnUnchangedHistoryIsLeftAlone(): void
    {
        $dbh = $this->database();
        $id = $this->insert('Left in Courts of Justice', '2007-02-06 00:00:00', 'failed committee');
        $stmt = $dbh->prepare('SELECT id, status, date, translation, chamber, lis_vote_id, date_created
            FROM bills_status WHERE bill_id = ?');
        $stmt->execute([self::BILL_ID]);

        HistorySync::apply($dbh, self::BILL_ID, self::SESSION_ID, HistorySync::plan($stmt->fetchAll(PDO::FETCH_ASSOC), [
            $this->lis('Left in Courts of Justice', '2007-02-06 00:00:00'),
        ]));

        $this->assertSame([$id], array_map('intval', $dbh->query('SELECT id FROM bills_status WHERE bill_id = '
            . self::BILL_ID)->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function row(int $id, string $status, string $date, ?string $translation = null, string $created = '2016-03-17 02:04:16'): array
    {
        return ['id' => $id, 'status' => $status, 'date' => $date, 'translation' => $translation,
            'chamber' => null, 'lis_vote_id' => null, 'date_created' => $created];
    }

    private function lis(string $status, string $date, ?string $chamber = null, ?string $vote = null): array
    {
        return ['chamber' => $chamber, 'date' => str_replace('T', ' ', $date), 'status' => $status, 'lis_vote_id' => $vote];
    }

    private function insert(string $status, string $date, ?string $translation): int
    {
        $this->dbh->prepare('INSERT INTO bills_status (bill_id, session_id, status, translation, date, date_created)
            VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([self::BILL_ID, self::SESSION_ID, $status, $translation, $date, '2007-03-21 02:00:00']);

        return (int) $this->dbh->lastInsertId();
    }

    private function database(): PDO
    {
        $dbh = @(new Database())->connect();
        if (!($dbh instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dbh = $dbh;
        $this->tearDown();

        return $dbh;
    }
}
