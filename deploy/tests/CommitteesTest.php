<?php

use PHPUnit\Framework\TestCase;
use RsMachine\Committees;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * How LIS's committees become rows of committees.
 *
 * deploy/tests/data/lis_api/committee_list_house.json is the House's committees and
 * subcommittees from getcommitteelistasync (includeSubCommittees=true), as LIS returned them for
 * the 2027 session in December 2026.
 */
class CommitteesTest extends TestCase
{
    /** @var array<string,array<string,mixed>> The sample's committees, by number. */
    private array $sample = [];

    private ?PDO $dbh = null;

    /** @var array<int,string> Names to put back afterward, by committee ID. */
    private array $renamed = [];

    /** @var array<int,?string> Meeting times to put back afterward, by committee ID. */
    private array $rescheduled = [];

    protected function setUp(): void
    {
        $sample = json_decode(
            file_get_contents(__DIR__ . '/data/lis_api/committee_list_house.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        foreach ($sample['Committees'] as $committee) {
            $this->sample[$committee['CommitteeNumber']] = $committee;
        }
    }

    protected function tearDown(): void
    {
        if ($this->dbh !== null) {
            $this->dbh->exec("DELETE FROM committees WHERE name = 'Test Subcommittee New'");
            $restore = $this->dbh->prepare('UPDATE committees SET name = :name WHERE id = :id');
            foreach ($this->renamed as $id => $name) {
                $restore->execute([':name' => $name, ':id' => $id]);
            }
            $restore = $this->dbh->prepare('UPDATE committees SET meeting_time = :time WHERE id = :id');
            foreach ($this->rescheduled as $id => $time) {
                $restore->execute([':time' => $time, ':id' => $id]);
            }
        }
    }

    public function testACommittee(): void
    {
        $this->assertSame([
            'chamber'       => 'house',
            'lis_id'        => 1,
            'parent_lis_id' => null,
            'name'          => 'Agriculture, Chesapeake and Natural Resources',
            'meeting_time'  => null,
        ], Committees::fromLis($this->sample['H01'], '2026-12-08'));
    }

    public function testASubcommitteesNameLosesItsPrefixAndExtraSpaces(): void
    {
        // "HAPP     Sub: Compensation  and Retirement"
        $sub = Committees::fromLis($this->sample['H02002'], '2026-12-08');
        $this->assertSame('Compensation and Retirement', $sub['name']);
        $this->assertSame(2002, $sub['lis_id']);
        $this->assertSame(2, $sub['parent_lis_id']);
    }

    public function testACommitteeThatHasEndedIsNotListed(): void
    {
        $ended = ['EffectiveEndDate' => '2026-12-01T00:00:00'] + $this->sample['H01'];
        $this->assertNull(Committees::fromLis($ended, '2026-12-08'));

        $ending = ['EffectiveEndDate' => '2027-01-13T00:00:00'] + $this->sample['H01'];
        $this->assertNotNull(Committees::fromLis($ending, '2026-12-08'));
    }

    public function testAMeetingTimeLosesExtraSpaces(): void
    {
        $committee = ['MeetingNote' => " Monday and Wednesday, 8:00 a.m., House Committee  Room A-008 "]
            + $this->sample['H09'];
        $this->assertSame(
            'Monday and Wednesday, 8:00 a.m., House Committee Room A-008',
            Committees::fromLis($committee, '2026-12-08')['meeting_time']
        );
    }

    public function testAMeetingTimeThatCouldntBeFetchedIsUnknown(): void
    {
        $committee = $this->sample['H09'];
        unset($committee['MeetingNote']);
        $this->assertArrayNotHasKey('meeting_time', Committees::fromLis($committee, '2026-12-08'));
    }

    public function testAnUnknownMeetingTimeIsKept(): void
    {
        $listed = $this->listed('house', 10, null, 'Finance');
        unset($listed['meeting_time']);
        $stored = ['meeting_time' => 'Monday, 7:00 a.m.'] + $this->stored(7, 'house', 10, null, 'Finance', 'finance');

        $this->assertSame([], Committees::changes([$listed], [$stored])['update']);
    }

    public function testAMeetingTimeThatLisNoLongerHasIsCleared(): void
    {
        $stored = ['meeting_time' => 'Monday, 7:00 a.m.'] + $this->stored(7, 'house', 10, null, 'Finance', 'finance');

        $this->assertSame(
            [7 => ['meeting_time' => null]],
            Committees::changes([$this->listed('house', 10, null, 'Finance')], [$stored])['update']
        );
    }

    public function testAnUnreadableNumberIsNotACommittee(): void
    {
        $this->assertNull(Committees::fromLis(['CommitteeNumber' => 'X1'] + $this->sample['H01'], '2026-12-08'));
    }

    public function testAStoredCommitteesNumberIsLisNumber(): void
    {
        $this->assertSame('H02', Committees::number('house', 2, false));
        $this->assertSame('H02001', Committees::number('house', 2001, true));
        $this->assertSame('S13', Committees::number('senate', 13, false));
        $this->assertSame('S01104', Committees::number('senate', 1104, true));
    }

    /**
     * committee_members finds each stored committee in LIS by its number, so every committee and
     * subcommittee that LIS lists must have the number it was stored from.
     */
    public function testEveryStoredCommitteeGetsBackTheNumberItWasStoredFrom(): void
    {
        $checked = 0;
        foreach ($this->sample as $number => $committee) {
            $stored = Committees::fromLis($committee, '2026-12-08');
            if ($stored === null) {
                continue;
            }
            $this->assertSame(
                $number,
                Committees::number($stored['chamber'], $stored['lis_id'], $stored['parent_lis_id'] !== null)
            );
            $checked++;
        }
        $this->assertGreaterThan(50, $checked);
    }

    public function testAMissingCommitteeAndItsSubcommitteeAreAdded(): void
    {
        $changes = Committees::changes([
            $this->listed('house', 2401, 24, 'Health'),
            $this->listed('house', 24, null, 'Health and Human Services'),
        ], []);

        $this->assertSame([], $changes['update']);
        $this->assertSame([], $changes['end']);
        $this->assertCount(2, $changes['insert']);
        // The parent comes first, so that it has an ID for its subcommittee.
        $this->assertSame(24, $changes['insert'][0]['lis_id']);
        $this->assertSame('health-human-services', $changes['insert'][0]['shortname']);
        $this->assertSame(24, $changes['insert'][1]['parent_lis_id']);
        $this->assertNull($changes['insert'][1]['shortname']);
    }

    public function testARenamedCommitteeKeepsItsShortname(): void
    {
        $changes = Committees::changes(
            [$this->listed('house', 21, null, 'Communications, Technology and Innovation')],
            [$this->stored(13, 'house', 21, null, 'Science and Technology', 'science')]
        );

        $this->assertSame([13 => ['name' => 'Communications, Technology and Innovation']], $changes['update']);
        $this->assertSame([], $changes['insert']);
    }

    public function testASubcommitteeIsMatchedUnderItsParent(): void
    {
        $changes = Committees::changes(
            [
                $this->listed('house', 2, null, 'Appropriations'),
                $this->listed('house', 2003, 2, 'Elementary & Secondary Education'),
            ],
            [
                $this->stored(2, 'house', 2, null, 'Appropriations', 'appropriations'),
                $this->stored(114, 'house', 2003, 2, 'Economic Development', null),
            ]
        );

        $this->assertSame([114 => ['name' => 'Elementary & Secondary Education']], $changes['update']);
        $this->assertSame([], $changes['insert']);
        $this->assertSame([], $changes['end']);
    }

    public function testACommitteeListedAgainIsReopened(): void
    {
        $changes = Committees::changes(
            [$this->listed('house', 24, null, 'Health and Human Services')],
            [
                $this->stored(107, 'house', 24, null, 'Health and Human Services', 'human-services', '2026-01-14'),
                $this->stored(145, 'house', 12, null, 'Health, Welfare and Institutions', 'health'),
            ]
        );

        $this->assertSame([107 => ['date_ended' => null]], $changes['update']);
        $this->assertSame([145], $changes['end']);
    }

    public function testAnOpenRowIsPreferredToAnEndedOne(): void
    {
        $changes = Committees::changes(
            [$this->listed('senate', 13, null, 'Courts of Justice')],
            [
                $this->stored(17, 'senate', 13, null, 'Courts of Justice', 'courts', '2026-01-14'),
                $this->stored(168, 'senate', 13, null, 'Judiciary', 'courts'),
            ]
        );

        $this->assertSame([168 => ['name' => 'Courts of Justice']], $changes['update']);
        $this->assertSame([], $changes['end']);
    }

    public function testAnUnchangedCommitteeIsLeftAlone(): void
    {
        $this->assertSame(['insert' => [], 'update' => [], 'end' => []], Committees::changes(
            [$this->listed('house', 10, null, 'Finance')],
            [$this->stored(7, 'house', 10, null, 'Finance', 'finance')]
        ));
    }

    public function testASubcommitteeOfAnUnlistedCommitteeIsIgnored(): void
    {
        $changes = Committees::changes([$this->listed('house', 9901, 99, 'Orphan')], []);
        $this->assertSame([], $changes['insert']);
    }

    public function testShortnamesAreUnique(): void
    {
        $this->assertSame('finance', Committees::shortname('Committee on Finance', []));
        $this->assertSame('finance-2', Committees::shortname('Finance', ['finance']));
        $this->assertLessThanOrEqual(32, strlen(Committees::shortname(
            'Privileges and Elections and Rules and Reapportionment and Redistricting',
            []
        )));
    }

    public function testApplyChangesTheTable(): void
    {
        $dbh = $this->database();
        $lis = $this->lisFromTable($dbh);
        [$parent] = array_values(array_filter($lis, static fn($c) => strlen($c['CommitteeNumber']) === 3));

        // Rename one committee, and add a subcommittee to another.
        $target = $lis[1];
        $this->renamed[(int) $target['_id']] = $target['Name'];
        $lis[1]['Name'] = 'Renamed by CommitteesTest';

        // Give another a meeting time longer than the column holds.
        $scheduled = $lis[2];
        $this->rescheduled[(int) $scheduled['_id']] = $scheduled['MeetingNote'];
        $lis[2]['MeetingNote'] = str_repeat('Tuesday and Thursday, 9:00 a.m., Senate Room A; ', 10);
        $lis[] = [
            'CommitteeID'       => 99999,
            'CommitteeNumber'   => $parent['CommitteeNumber'] . '987',
            'ChamberCode'       => $parent['ChamberCode'],
            'ParentCommitteeID' => $parent['CommitteeID'],
            'Name'              => 'XYZ      Sub: Test Subcommittee New',
            'MeetingNote'       => null,
            'EffectiveEndDate'  => null,
        ];

        $changes = Committees::apply($dbh, $lis, '2026-12-08', '2027-01-13');

        $this->assertSame([], $changes['end']);
        $this->assertSame(['name' => 'Renamed by CommitteesTest'], $changes['update'][(int) $target['_id']]);
        $length = (int) $dbh->query(
            "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'committees' AND COLUMN_NAME = 'meeting_time'"
        )->fetchColumn();
        $time = $dbh->query('SELECT meeting_time FROM committees WHERE id = ' . (int) $scheduled['_id'])->fetchColumn();
        $this->assertSame($length, mb_strlen($time));
        $this->assertStringStartsWith('Tuesday and Thursday, 9:00 a.m., Senate Room A;', $time);
        $this->assertStringEndsWith('…', $time);
        $this->assertCount(1, $changes['insert']);
        $new = $dbh->query('SELECT * FROM committees WHERE id = ' . $changes['insert'][0]['id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Test Subcommittee New', $new['name']);
        $this->assertSame((string) $parent['_id'], (string) $new['parent_id']);
        $this->assertSame('2027-01-13', $new['date_started']);
        $this->assertNull($new['date_ended']);

        // Run again, and nothing changes.
        $again = Committees::apply($dbh, $lis, '2026-12-08', '2027-01-13');
        $this->assertSame(['insert' => [], 'update' => [], 'end' => []], $again);
    }

    public function testApplyRefusesToEndMostCommittees(): void
    {
        $dbh = $this->database();
        $parents = array_values(array_filter($this->lisFromTable($dbh), static fn($c) => strlen($c['CommitteeNumber']) === 3));
        $open = (int) $dbh->query('SELECT COUNT(*) FROM committees WHERE date_ended IS NULL')->fetchColumn();
        if ($open - count($parents) <= $open * Committees::MAXIMUM_ENDED) {
            $this->markTestSkipped('The test data has too few subcommittees');
        }

        try {
            Committees::apply($dbh, $parents, '2026-12-08', '2027-01-13');
            $this->fail('It ended most committees');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('may be incomplete', $e->getMessage());
        }
        $this->assertSame($open, (int) $dbh->query('SELECT COUNT(*) FROM committees WHERE date_ended IS NULL')->fetchColumn());
    }

    public function testApplyRefusesAListWithTooFewCommittees(): void
    {
        $dbh = $this->database();
        $this->expectException(RuntimeException::class);
        Committees::apply($dbh, [$this->sample['H01']], '2026-12-08', '2027-01-13');
    }

    /**
     * @return array{chamber:string,lis_id:int,parent_lis_id:?int,name:string,meeting_time:?string}
     */
    private function listed(string $chamber, int $lisId, ?int $parentLisId, string $name): array
    {
        return [
            'chamber'       => $chamber,
            'lis_id'        => $lisId,
            'parent_lis_id' => $parentLisId,
            'name'          => $name,
            'meeting_time'  => null,
        ];
    }

    /**
     * A row of committees, as PDO returns it (numbers as strings). A subcommittee's parent is given
     * by its LIS number, and must have the same ID.
     *
     * @return array<string,mixed>
     */
    private function stored(
        int $id,
        string $chamber,
        int $lisId,
        ?int $parentId,
        string $name,
        ?string $shortname,
        ?string $ended = null
    ): array {
        return [
            'id'           => (string) $id,
            'lis_id'       => (string) $lisId,
            'parent_id'    => $parentId === null ? null : (string) $parentId,
            'chamber'      => $chamber,
            'name'         => $name,
            'shortname'    => $shortname,
            'meeting_time' => null,
            'date_ended'   => $ended,
        ];
    }

    /**
     * The open committees in the test database, as LIS would list them, each with its row's ID as
     * _id. Applying it changes nothing.
     *
     * @return list<array<string,mixed>>
     */
    private function lisFromTable(PDO $dbh): array
    {
        $rows = $dbh->query(
            'SELECT c.id, c.lis_id, c.chamber, c.name, c.meeting_time, c.parent_id, p.lis_id AS parent_lis_id
            FROM committees c LEFT JOIN committees p ON p.id = c.parent_id
            WHERE c.date_ended IS NULL AND c.lis_id IS NOT NULL
            ORDER BY c.parent_id IS NOT NULL, c.id'
        )->fetchAll(PDO::FETCH_ASSOC);

        $lis = [];
        foreach ($rows as $row) {
            $code = $row['chamber'] === 'house' ? 'H' : 'S';
            $number = $row['parent_id'] === null
                ? $code . str_pad((string) $row['lis_id'], 2, '0', STR_PAD_LEFT)
                : $code . str_pad((string) $row['lis_id'], 5, '0', STR_PAD_LEFT);
            $lis[] = [
                '_id'               => (int) $row['id'],
                'CommitteeID'       => (int) $row['id'],
                'CommitteeNumber'   => $number,
                'ChamberCode'       => $code,
                'ParentCommitteeID' => $row['parent_id'] === null ? null : (int) $row['parent_id'],
                'Name'              => $row['name'],
                'MeetingNote'       => $row['meeting_time'],
                'EffectiveEndDate'  => null,
            ];
        }
        return $lis;
    }

    private function database(): PDO
    {
        $dbh = @(new Database())->connect();
        if (!$dbh) {
            $this->markTestSkipped('Database not available');
        }
        $this->dbh = $dbh;
        $lis = $this->lisFromTable($dbh);
        foreach (['H', 'S'] as $code) {
            $parents = array_filter($lis, static fn($c) => $c['ChamberCode'] === $code && strlen($c['CommitteeNumber']) === 3);
            if (count($parents) < Committees::MINIMUM_PER_CHAMBER) {
                $this->markTestSkipped('The test data has too few committees');
            }
        }
        return $dbh;
    }
}
