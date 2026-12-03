<?php

use PHPUnit\Framework\TestCase;
use RsMachine\EarlierTerms;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * Legislators' earlier terms, from LIS's lists of each session's members (src/EarlierTerms.php,
 * used by utilities/backfill_terms.php).
 *
 * The examples are modeled on real ones: John Cosgrove, a delegate until he became a senator in
 * 2013, whose only term began on a placeholder date; Mark Dudenhefer, out of the House for two
 * years under one member record; and the members who left in January 2020, whom LIS lists in the
 * year's sessions with a placeholder end date.
 */
class EarlierTermsTest extends TestCase
{
    /** Our sessions: one before each redistricting, and after. */
    private const SESSIONS = [
        ['id' => 1, 'lis_id' => '101', 'date_started' => '2010-01-13', 'date_ended' => '2010-03-14'],
        ['id' => 2, 'lis_id' => '111', 'date_started' => '2011-01-12', 'date_ended' => '2011-02-27'],
        ['id' => 3, 'lis_id' => '121', 'date_started' => '2012-01-11', 'date_ended' => '2012-03-10'],
        ['id' => 4, 'lis_id' => '131', 'date_started' => '2013-01-09', 'date_ended' => '2013-02-23'],
        ['id' => 5, 'lis_id' => '141', 'date_started' => '2014-01-08', 'date_ended' => '2014-03-08'],
        ['id' => 6, 'lis_id' => '151', 'date_started' => '2015-01-14', 'date_ended' => '2015-02-27'],
    ];

    /** House District 78, and Senate District 14, before and after 2011's redistricting. */
    private const DISTRICTS = [
        ['id' => 78, 'chamber' => 'house', 'number' => 78, 'date_started' => '0000-00-00', 'date_ended' => '2011-04-18'],
        ['id' => 218, 'chamber' => 'house', 'number' => 78, 'date_started' => '2011-04-19', 'date_ended' => null],
        ['id' => 14, 'chamber' => 'senate', 'number' => 14, 'date_started' => '0000-00-00', 'date_ended' => '2011-04-18'],
        ['id' => 214, 'chamber' => 'senate', 'number' => 14, 'date_started' => '2011-04-19', 'date_ended' => null],
    ];

    private const PEOPLE = [
        ['id' => 23, 'shortname' => 'jacosgrove', 'name' => 'Cosgrove, John', 'name_formal' => 'John A. Cosgrove, Jr.'],
        ['id' => 56, 'shortname' => 'dwmarsden', 'name' => 'Marsden, David', 'name_formal' => 'David W. Marsden'],
        ['id' => 305, 'shortname' => 'wcmims', 'name' => 'Mims, Bill', 'name_formal' => 'William C. Mims'],
    ];

    /** Cosgrove's one term: in the Senate, from a placeholder date. */
    private const COSGROVE_SENATE = [
        'id' => 9023, 'person_id' => 23, 'name_formatted' => 'Sen. John Cosgrove (R-Chesapeake)',
        'lis_shortname' => 'cosgrove', 'lis_id' => '90', 'chamber' => 'senate', 'party' => 'R',
        'district_id' => 214, 'date_started' => '2002-01-01', 'date_ended' => null, 'place' => 'Chesapeake',
    ];

    /**
     * A member record, as LIS lists it.
     */
    private static function member(int $id, string $number, string $name, int $identity, string $district,
        string $party, string $began, ?string $ended = null, ?string $status = 'Active'): array
    {
        return [
            'MemberID' => $id, 'IdentityID' => $identity, 'MemberNumber' => $number,
            'ListDisplayName' => $name, 'PatronDisplayName' => explode(',', $name)[0],
            'ChamberCode' => $number[0], 'DistrictName' => $district, 'DistrictID' => (int) $district,
            'PartyCode' => $party, 'ServiceBeginDate' => $began . 'T00:00:00',
            'ServiceEndDate' => $ended === null ? null : $ended . 'T00:00:00', 'MemberStatus' => $status,
        ];
    }

    /** Cosgrove's House record (2001 to 2013), and his Senate one (since), by session. */
    private static function cosgroveRosters(): array
    {
        $house = self::member(90, 'H0143', 'Cosgrove, John A.', 80, '78th', 'R', '2001-11-12', '2013-08-16');
        $senate = self::member(91, 'S0090', 'Cosgrove, John A., Jr.', 80, '14th', 'R', '2013-08-16');
        return [
            '20101' => [$house], '20111' => [$house], '20121' => [$house], '20131' => [$house],
            '20141' => [$senate], '20151' => [$senate],
        ];
    }

    private static function plan(array $rosters, array $terms, array $people = self::PEOPLE): array
    {
        return EarlierTerms::plan(self::SESSIONS, $rosters, $people, $terms, self::DISTRICTS);
    }

    public function testAddsAnEarlierTermInTheOtherChamberForEachDistrict(): void
    {
        $plan = self::plan(self::cosgroveRosters(), [self::COSGROVE_SENATE]);

        $this->assertSame([], $plan['unmatched']);
        $this->assertSame([], $plan['problems']);
        $this->assertCount(2, $plan['add']);
        [$before, $after] = $plan['add'];

        // Before redistricting, from when his service began, until the day after his last session.
        $this->assertSame(23, $before['person_id']);
        $this->assertSame('house', $before['chamber']);
        $this->assertSame(143, $before['lis_id']);
        $this->assertSame(78, $before['district_id']);
        $this->assertSame('2001-11-12', $before['date_started']);
        $this->assertSame('2011-02-27', $before['date_ended']);
        $this->assertSame('identity', $before['how']);

        // After, until his service ended.
        $this->assertSame(218, $after['district_id']);
        $this->assertSame('2011-02-28', $after['date_started']);
        $this->assertSame('2013-08-16', $after['date_ended']);

        // Named as in his existing term, but for the House.
        $this->assertSame('Del. John Cosgrove (R-Chesapeake)', $before['name_formatted']);
        $this->assertSame('cosgrove', $before['lis_shortname']);
        $this->assertSame('Chesapeake', $before['place']);
    }

    public function testCorrectsTheStartOfATermThatTheNewOnesOverlap(): void
    {
        $plan = self::plan(self::cosgroveRosters(), [self::COSGROVE_SENATE]);

        $this->assertSame([[
            'term_id' => 9023, 'person_id' => 23, 'field' => 'date_started', 'from' => '2002-01-01', 'to' => '2013-08-16',
        ]], $plan['correct']);
    }

    public function testLeavesTheEndOfATermThatNothingOverlaps(): void
    {
        $rosters = self::cosgroveRosters();
        $ended = self::member(91, 'S0090', 'Cosgrove, John A., Jr.', 80, '14th', 'R', '2013-08-16', '2015-01-20');
        $rosters['20151'] = [$ended];
        $term = ['date_ended' => '2016-01-12'] + self::COSGROVE_SENATE;

        $plan = self::plan($rosters, [$term]);

        $this->assertSame(['date_started'], array_column($plan['correct'], 'field'));
    }

    public function testAddsNothingThatAnExistingTermCovers(): void
    {
        $house = [
            'id' => 9024, 'person_id' => 23, 'name_formatted' => 'Del. John Cosgrove (R-Chesapeake)',
            'lis_shortname' => 'cosgrove', 'lis_id' => '143', 'chamber' => 'house', 'party' => 'R',
            // A few days off from LIS's dates, as ours often are.
            'district_id' => 218, 'date_started' => '2001-11-20', 'date_ended' => '2013-08-10', 'place' => 'Chesapeake',
        ];
        $senate = ['date_started' => '2013-08-16'] + self::COSGROVE_SENATE;

        $plan = self::plan(self::cosgroveRosters(), [$house, $senate]);

        $this->assertSame([], $plan['add']);
        $this->assertSame([], $plan['correct']);
    }

    public function testRunningItAgainAfterwardChangesNothing(): void
    {
        $plan = self::plan(self::cosgroveRosters(), [self::COSGROVE_SENATE]);
        $terms = [['date_started' => '2013-08-16'] + self::COSGROVE_SENATE];
        foreach ($plan['add'] as $i => $term) {
            $terms[] = ['id' => 9100 + $i] + $term;
        }

        $again = self::plan(self::cosgroveRosters(), $terms);

        $this->assertSame([], $again['add']);
        $this->assertSame([], $again['correct']);
    }

    public function testExtendsATermThatEndsTooSoonInsteadOfAddingOneBesideIt(): void
    {
        // In office through 2015, but our term ends in 2014.
        $term = ['date_started' => '2013-08-16', 'date_ended' => '2014-03-08'] + self::COSGROVE_SENATE;
        $rosters = self::cosgroveRosters();
        $rosters['20101'] = $rosters['20111'] = $rosters['20121'] = $rosters['20131'] = [];

        $plan = self::plan($rosters, [$term]);

        $this->assertSame([], $plan['add']);
        $this->assertSame([[
            'term_id' => 9023, 'field' => 'date_ended', 'from' => '2014-03-08', 'to' => null, 'person_id' => 23,
        ]], $plan['correct']);
    }

    public function testSplitsATermWhereTheyWereOutOfOffice(): void
    {
        // Under one member record, but missing from the 2012 and 2013 sessions.
        $member = self::member(124, 'H0234', 'Dudenhefer, L. Mark', 99, '78th', 'R', '2009-11-16', '2016-01-09');
        $rosters = ['20101' => [$member], '20111' => [$member], '20141' => [$member], '20151' => [$member]];
        $people = [['id' => 357, 'shortname' => 'lmdudenhefer', 'name' => 'Dudenhefer, Mark', 'name_formal' => 'L. Mark Dudenhefer']];

        $plan = self::plan($rosters, [], $people);

        $this->assertSame(
            [['2009-11-16', '2012-01-10'], ['2013-02-24', '2016-01-09']],
            array_map(fn($t) => [$t['date_started'], $t['date_ended']], $plan['add'])
        );
    }

    public function testSkipsAMemberRecordWhoseDatesAreWrong(): void
    {
        $member = self::member(323, 'H0132', 'Pollard, Albert C., Jr.', 294, '78th', 'D', '1999-11-15', '2012-01-10');
        $rosters = ['20101' => [$member], '20141' => [$member]];
        $people = [['id' => 324, 'shortname' => 'acpollard', 'name' => 'Pollard, Albert', 'name_formal' => 'Albert C. Pollard, Jr.']];
        $term = [
            'id' => 324, 'person_id' => 324, 'name_formatted' => 'Del. Albert Pollard (D-Lively)',
            'lis_shortname' => 'pollard', 'lis_id' => '132', 'chamber' => 'house', 'party' => 'D',
            'district_id' => 218, 'date_started' => '2012-02-20', 'date_ended' => '2016-01-10', 'place' => 'Lively',
        ];

        $plan = self::plan($rosters, [$term], $people);

        $this->assertSame([], $plan['add']);
        $this->assertSame([], $plan['correct']);
        $this->assertSame([], $plan['unmatched']);
        $this->assertCount(1, $plan['problems']);
        $this->assertStringStartsWith('H0132 (Pollard, Albert C., Jr.) skipped', $plan['problems'][0]);
    }

    public function testCountsOnlyThoseWhoServedInEachSession(): void
    {
        $people = [['id' => 42, 'shortname' => 'tdhugo', 'name' => 'Hugo, Tim', 'name_formal' => 'Timothy D. Hugo']];
        $serving = self::member(192, 'H0162', 'Hugo, Timothy D.', 175, '78th', 'R', '2002-07-15', '2015-02-01');
        // Listed after he left, as not active, with a placeholder end date that falls during the
        // second of those sessions, which doesn't mean that he left during it.
        $gone = self::member(192, 'H0162', 'Hugo, Timothy D.', 175, '78th', 'R', '2002-07-15', '2015-02-01', null);
        $rosters = ['20101' => [$serving], '20111' => [$serving], '20121' => [$serving], '20131' => [$serving],
            '20141' => [$gone], '20151' => [$gone]];

        $plan = self::plan($rosters, [], $people);

        // Until the day before the first session he was listed in without serving.
        $this->assertSame('2014-01-07', $plan['add'][count($plan['add']) - 1]['date_ended']);
    }

    public function testCountsThoseWhoLeftDuringASession(): void
    {
        // Not active, because he left two days into it.
        $mims = self::member(280, 'S0054', 'Mims, William C.', 255, '14th', 'R', '1997-11-17', '2010-01-15', null);

        $plan = self::plan(['20101' => [$mims]], []);

        $this->assertCount(1, $plan['add']);
        $this->assertSame(305, $plan['add'][0]['person_id']);
        $this->assertSame('2010-01-15', $plan['add'][0]['date_ended']);
    }

    public function testMatchesByNameOrInitialWhenThereIsNothingElse(): void
    {
        $stints = [
            1 => ['member' => self::member(1, 'S0054', 'Mims, William C.', 1, '14th', 'R', '1997-11-17')],
            2 => ['member' => self::member(2, 'H0184', 'Marsden, Dave W.', 2, '78th', 'D', '2005-11-14')],
            3 => ['member' => self::member(3, 'H0999', 'Nobody, Someone', 3, '78th', 'D', '2005-11-14')],
        ];

        [$person_of, $how] = EarlierTerms::match($stints, self::PEOPLE, []);

        // By people.name_formal ("William C. Mims"), not people.name ("Mims, Bill").
        $this->assertSame(305, $person_of[1]);
        $this->assertSame('name', $how[1]);
        // "Dave" is "David" only by its initial.
        $this->assertSame(56, $person_of[2]);
        $this->assertSame('initial', $how[2]);
        $this->assertArrayNotHasKey(3, $person_of);
    }

    public function testDoesNotMatchANameThatTwoPeopleShare(): void
    {
        $people = [
            ['id' => 1, 'shortname' => 'jsmith', 'name' => 'Smith, John', 'name_formal' => 'John Smith'],
            ['id' => 2, 'shortname' => 'jsmith2', 'name' => 'Smith, John', 'name_formal' => 'John Q. Smith'],
        ];
        $stints = [1 => ['member' => self::member(1, 'H0001', 'Smith, John', 1, '78th', 'D', '2005-11-14')]];

        [$person_of] = EarlierTerms::match($stints, $people, []);

        $this->assertSame([], $person_of);
    }

    public function testDoesNotMatchByAnIdentityThatLeadsToTwoPeople(): void
    {
        $stints = [
            1 => ['member' => self::member(1, 'H0001', 'Smith, John', 7, '78th', 'D', '2005-11-14')],
            2 => ['member' => self::member(2, 'H0002', 'Jones, Mary', 7, '78th', 'D', '2005-11-14')],
            3 => ['member' => self::member(3, 'S0003', 'Brown, Pat', 7, '14th', 'D', '2009-11-14')],
        ];
        $terms = [
            ['person_id' => 10, 'chamber' => 'house', 'lis_id' => '1'],
            ['person_id' => 11, 'chamber' => 'house', 'lis_id' => '2'],
        ];

        [$person_of] = EarlierTerms::match($stints, [], $terms);

        $this->assertSame([1 => 10, 2 => 11], $person_of);
    }

    public function testUsesTheDistrictsIdWhereItsNameHasNoNumber(): void
    {
        $member = ['DistrictName' => '*th', 'DistrictID' => 78] + self::member(90, 'H0143', 'Cosgrove, John A.', 80, '78th', 'R', '2001-11-12', '2013-08-16');
        $rosters = ['20101' => [$member]];

        $plan = self::plan($rosters, [self::COSGROVE_SENATE]);

        $this->assertSame(78, $plan['add'][0]['district_id']);
    }

    public function testReportsADistrictThatIsNotKnown(): void
    {
        $member = self::member(90, 'H0143', 'Cosgrove, John A.', 80, '99th', 'R', '2001-11-12', '2013-08-16');

        $plan = self::plan(['20101' => [$member]], [self::COSGROVE_SENATE]);

        $this->assertSame([], $plan['add']);
        $this->assertStringContainsString('no house district 99 on 2010-01-13', $plan['problems'][0]);
    }

    public function testStartsANewTermWhenTheyChangeParties(): void
    {
        $member = self::member(90, 'H0143', 'Cosgrove, John A.', 80, '78th', 'R', '2009-11-16', '2011-02-27');
        $independent = ['PartyCode' => 'I'] + $member;

        $plan = self::plan(['20101' => [$member], '20111' => [$independent]], [self::COSGROVE_SENATE]);

        $this->assertSame(['R', 'I'], array_column($plan['add'], 'party'));
        $this->assertSame('Del. John Cosgrove (I-Chesapeake)', $plan['add'][1]['name_formatted']);
    }

    /**
     * apply(), against the database: it adds and corrects, and if a term has changed since the
     * plan was made, changes nothing.
     */
    public function testAppliesAPlanAllOrNothing(): void
    {
        $dbh = @(new Database())->connect();
        if (!($dbh instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $person = 64999;
        $dbh->exec('DELETE FROM terms WHERE person_id = ' . $person);

        try {
            $dbh->exec("INSERT INTO terms (person_id, name_formatted, lis_shortname, lis_id, chamber, party,
                district_id, date_started, partisanship, date_created, date_modified)
                VALUES ($person, 'Sen. Test Person (R-Test)', 'person', 90, 'senate', 'R', 214, '2002-01-01', 0, NOW(), NOW())");
            $existing = (int) $dbh->lastInsertId();
            $plan = [
                'add' => [[
                    'person_id' => $person, 'name_formatted' => 'Del. Test Person (R-Test)', 'lis_shortname' => 'person',
                    'lis_id' => 143, 'chamber' => 'house', 'party' => 'R', 'district_id' => 218,
                    'date_started' => '2001-11-12', 'date_ended' => '2013-08-16', 'place' => null,
                ]],
                'correct' => [[
                    'term_id' => $existing, 'person_id' => $person, 'field' => 'date_started', 'from' => '2002-01-01', 'to' => '2013-08-16',
                ]],
            ];

            // A correction whose term has changed since: nothing is changed.
            $stale = $plan;
            $stale['correct'][0]['from'] = '1999-01-01';
            try {
                EarlierTerms::apply($dbh, $stale);
                $this->fail('A stale correction should have stopped it');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('nothing was changed', $e->getMessage());
            }
            $this->assertSame(1, (int) $dbh->query('SELECT COUNT(*) FROM terms WHERE person_id = ' . $person)->fetchColumn());

            $this->assertSame(['added' => 1, 'corrected' => 1], EarlierTerms::apply($dbh, $plan));
            $rows = array_map(
                fn(array $row) => array_map(fn($v) => $v === null ? null : (string) $v, $row),
                $dbh->query('SELECT chamber, lis_id, district_id, date_started, date_ended, partisanship
                    FROM terms WHERE person_id = ' . $person . ' ORDER BY date_started')->fetchAll(PDO::FETCH_ASSOC)
            );
            $this->assertSame([
                ['chamber' => 'house', 'lis_id' => '143', 'district_id' => '218', 'date_started' => '2001-11-12',
                    'date_ended' => '2013-08-16', 'partisanship' => '0'],
                ['chamber' => 'senate', 'lis_id' => '90', 'district_id' => '214', 'date_started' => '2013-08-16',
                    'date_ended' => null, 'partisanship' => '0'],
            ], $rows);
        } finally {
            $dbh->exec('DELETE FROM terms WHERE person_id = ' . $person);
        }
    }
}
