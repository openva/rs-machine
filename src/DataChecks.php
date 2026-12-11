<?php

declare(strict_types=1);

namespace RsMachine;

use DateTimeImmutable;
use DateTimeInterface;
use PDO;
use RuntimeException;

/**
 * Checks for data that can't be right (a session with no votes, a legislator on 12 committees, a
 * bill with more copatrons than there were legislators), for cron/tasks/data_checks.php, which
 * reports what they find. Nothing here changes any data.
 *
 * Each check is a query returning one column, `item`, a public identifier of each offending
 * record ("2026 hb1234", "vote 291441", "person 458 (ssubramanyam)"), never anything else. Items
 * must be stable from one day to the next, since the task reports only those that are new, so they
 * name records rather than describing them (no counts).
 *
 * Queries can use these placeholders, each a comma-separated list of sessions.id:
 *   {sessions}       sessions that have begun, from the past few years (checks of bills, votes,
 *                    and other big tables are limited to these, both to keep them light and
 *                    because older sessions' gaps are known; see AGENTS.md)
 *   {final}          those of them whose outcomes are final (see SessionPhase)
 *   {final_regular}  those of them that are regular sessions
 *   {current}        the current session
 * and {narratives_final}, a derived table of (session_id, final), the date by which each of
 * {final}'s narratives should have been rewritten.
 */
final class DataChecks
{
    /** Logged, and sent to Slack: data that's missing, so the website is wrong. */
    public const int ALERT = 6;

    /** Logged: data that's wrong, or implausible, to be looked into. */
    public const int NOTICE = 5;

    /** How many years' sessions the checks of bills, votes, and the like cover. */
    private const int YEARS = 3;

    /** A session's name, for items: "2026", or "2026 special session 1". (Its alias must be s.) */
    private const string SESSION = "CONCAT(s.year, "
        . "IF(s.lis_id LIKE '__1', '', CONCAT(' special session ', IFNULL(s.suffix, ''))))";

    /** Terms current today. (Its alias must be t.) */
    private const string CURRENT_TERM = '(t.date_started <= CURDATE() AND '
        . '(t.date_ended IS NULL OR t.date_ended >= CURDATE()))';

    /**
     * Bills' statuses before they've left committee.
     */
    private const string IN_COMMITTEE = "'introduced', 'in committee', 'in subcommittee', 'passed subcommittee', "
        . "'passed committee'";

    /**
     * Every check, by name.
     *
     * @return array<string, array{problem: string, level: int, sql: string}>
     */
    public static function checks(): array
    {
        $session = self::SESSION;
        $bill = 'CONCAT(' . $session . ", ' ', b.number)";
        $current_term = self::CURRENT_TERM;
        $in_committee = self::IN_COMMITTEE;
        $failed = self::quoted(StatusTranslation::FAILED);
        $passed = self::quoted(StatusTranslation::PASSED);

        /*
         * People who served during a session, allowing for bills prefiled before it, by those
         * whose terms began with it, and by those whose terms ended just before it.
         */
        $served = static fn(string $person, string $session_alias): string =>
            'EXISTS (SELECT 1 FROM terms t WHERE t.person_id = ' . $person
            . ' AND t.date_started <= COALESCE(' . $session_alias . '.date_ended, CURDATE())'
            . ' AND (t.date_ended IS NULL OR t.date_ended >= ' . $session_alias . '.date_started - INTERVAL 120 DAY))';

        return [

            /*
             * ---- Missing data ------------------------------------------------------------------
             */

            'votes_by_session' => [
                'problem' => 'sessions have far fewer votes than they should (no more than half the average of '
                    . 'recent sessions, or none three weeks in)',
                'level' => self::ALERT,
                'sql' => "SELECT $session AS item
                    FROM sessions s
                    JOIN (SELECT session_id, COUNT(*) AS n FROM bills WHERE session_id IN ({sessions})
                        GROUP BY session_id) bills ON bills.session_id = s.id
                    LEFT JOIN (SELECT session_id, COUNT(*) AS n FROM votes WHERE session_id IN ({sessions})
                        GROUP BY session_id) votes ON votes.session_id = s.id
                    WHERE
                        (s.id IN ({final_regular}) AND COALESCE(votes.n, 0) < (
                            SELECT AVG(n) / 2 FROM (SELECT COUNT(*) AS n FROM votes
                                WHERE session_id IN ({final_regular}) GROUP BY session_id) recent))
                        OR (s.date_started < CURDATE() - INTERVAL 21 DAY AND bills.n >= 100 AND votes.n IS NULL)",
            ],

            'copatrons_by_session' => [
                'problem' => 'sessions have far fewer copatrons than they should (no more than half the average of '
                    . 'recent sessions, or none three weeks in)',
                'level' => self::ALERT,
                'sql' => "SELECT $session AS item
                    FROM sessions s
                    JOIN (SELECT session_id, COUNT(*) AS n FROM bills WHERE session_id IN ({sessions})
                        GROUP BY session_id) bills ON bills.session_id = s.id
                    LEFT JOIN (SELECT b.session_id, COUNT(*) AS n FROM bills_copatrons bc
                        JOIN bills b ON b.id = bc.bill_id WHERE b.session_id IN ({sessions})
                        GROUP BY b.session_id) copatrons ON copatrons.session_id = s.id
                    WHERE
                        (s.id IN ({final_regular}) AND COALESCE(copatrons.n, 0) < (
                            SELECT AVG(n) / 2 FROM (SELECT COUNT(*) AS n FROM bills_copatrons bc
                                JOIN bills b ON b.id = bc.bill_id WHERE b.session_id IN ({final_regular})
                                GROUP BY b.session_id) recent))
                        OR (s.date_started < CURDATE() - INTERVAL 21 DAY AND bills.n >= 100 AND copatrons.n IS NULL)",
            ],

            'bills_by_session' => [
                'problem' => 'regular sessions have less than half, or more than twice, the average number of bills '
                    . 'of recent ones',
                'level' => self::NOTICE,
                'sql' => "SELECT $session AS item
                    FROM sessions s
                    JOIN (SELECT session_id, COUNT(*) AS n FROM bills WHERE session_id IN ({final_regular})
                        GROUP BY session_id) bills ON bills.session_id = s.id,
                    (SELECT AVG(n) AS average FROM (SELECT COUNT(*) AS n FROM bills
                        WHERE session_id IN ({final_regular}) GROUP BY session_id) recent) recent
                    WHERE bills.n < recent.average / 2 OR bills.n > recent.average * 2",
            ],

            'bills_without_history' => [
                'problem' => 'bills introduced more than three days ago have no status history',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({sessions}) AND
                        b.date_introduced < CURDATE() - INTERVAL 3 DAY AND
                        NOT EXISTS (SELECT 1 FROM bills_status bs WHERE bs.bill_id = b.id)",
            ],

            'bills_without_status' => [
                'problem' => 'bills introduced more than three days ago have no status',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({sessions}) AND
                        b.date_introduced < CURDATE() - INTERVAL 3 DAY AND
                        (b.status IS NULL OR b.status = '')",
            ],

            'bills_without_summary' => [
                'problem' => 'bills introduced more than a week ago have no summary',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({sessions}) AND
                        b.date_introduced < CURDATE() - INTERVAL 7 DAY AND
                        (b.summary IS NULL OR b.summary = '')",
            ],

            'bills_without_lis_id' => [
                'problem' => 'current bills introduced more than two days ago have no LIS ID, so their history '
                    . 'can\'t be fetched',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({current}) AND
                        b.date_introduced < CURDATE() - INTERVAL 2 DAY AND
                        b.lis_id IS NULL",
            ],

            'text_not_retrieved' => [
                'problem' => 'versions of bills\' text couldn\'t be retrieved, after five or more tries',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT($session, ' ', ft.number) AS item
                    FROM bills_full_text ft JOIN sessions s ON s.id = ft.session_id
                    WHERE
                        ft.session_id IN ({sessions}) AND
                        ft.text IS NULL AND
                        ft.failed_retrievals >= 5",
            ],

            'votes_without_legislators' => [
                'problem' => 'votes have no record of how anyone voted',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('vote ', v.lis_id) AS item
                    FROM votes v
                    WHERE
                        v.session_id IN ({sessions}) AND
                        NOT EXISTS (SELECT 1 FROM representatives_votes rv WHERE rv.vote_id = v.id)",
            ],

            'votes_without_date' => [
                'problem' => 'votes recorded more than a day ago have no date',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('vote ', v.lis_id) AS item
                    FROM votes v
                    WHERE
                        v.session_id IN ({sessions}) AND
                        v.date IS NULL AND
                        v.date_created < NOW() - INTERVAL 1 DAY",
            ],

            'sessions_not_ended' => [
                'problem' => 'regular sessions that began more than 120 days ago have no adjournment date (special '
                    . 'sessions can stay open for more than a year, until LIS closes them; see RsMachine\\Sessions)',
                'level' => self::NOTICE,
                'sql' => "SELECT $session AS item
                    FROM sessions s
                    WHERE
                        s.lis_id LIKE '__1' AND
                        s.date_ended IS NULL AND
                        s.date_started < CURDATE() - INTERVAL 120 DAY AND
                        EXISTS (SELECT 1 FROM bills b WHERE b.session_id = s.id)",
            ],

            'current_terms_without_contact' => [
                'problem' => 'current legislators have no district office address or email address',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('person ', p.id, ' (', p.shortname, ')') AS item
                    FROM terms t JOIN people p ON p.id = t.person_id
                    WHERE
                        $current_term AND
                        (t.address_district IS NULL OR t.address_district = '' OR t.email IS NULL OR t.email = '')",
            ],

            /*
             * ---- Implausible numbers -----------------------------------------------------------
             */

            'bills_per_patron' => [
                'problem' => 'legislators are the chief patron of more than 100 bills in a session (the most in '
                    . 'recent years is 69)',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT($session, ' ', p.shortname) AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id JOIN people p ON p.id = b.chief_patron_id
                    WHERE b.session_id IN ({sessions})
                    GROUP BY b.session_id, b.chief_patron_id
                    HAVING COUNT(*) > 100",
            ],

            'copatrons_exceed_legislators' => [
                'problem' => 'bills have more copatrons than there were legislators in their session',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b
                    JOIN sessions s ON s.id = b.session_id
                    JOIN (SELECT bill_id, COUNT(*) AS n FROM bills_copatrons
                        WHERE bill_id IN (SELECT id FROM bills WHERE session_id IN ({sessions}))
                        GROUP BY bill_id) copatrons ON copatrons.bill_id = b.id
                    WHERE copatrons.n >= (
                        SELECT COUNT(DISTINCT t.person_id) FROM terms t
                        WHERE
                            t.date_started <= COALESCE(s.date_ended, CURDATE()) AND
                            (t.date_ended IS NULL OR t.date_ended >= s.date_started - INTERVAL 120 DAY)
                    )",
            ],

            'votes_exceed_chamber' => [
                'problem' => 'votes record more legislators\' votes than their chamber has members',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('vote ', v.lis_id) AS item
                    FROM votes v
                    JOIN (SELECT vote_id, COUNT(*) AS n FROM representatives_votes
                        WHERE vote_id IN (SELECT id FROM votes WHERE session_id IN ({sessions}))
                        GROUP BY vote_id) individuals ON individuals.vote_id = v.id
                    WHERE individuals.n > IF(v.chamber = 'house', 100, 40)",
            ],

            'committees_per_legislator' => [
                'problem' => 'legislators are current members of more than six committees (the most is five)',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('person ', p.id, ' (', p.shortname, ')') AS item
                    FROM committee_members cm
                    JOIN committees c ON c.id = cm.committee_id
                    JOIN people p ON p.id = cm.representative_id
                    WHERE cm.date_ended IS NULL AND c.parent_id IS NULL AND c.date_ended IS NULL
                    GROUP BY cm.representative_id
                    HAVING COUNT(*) > 6",
            ],

            'committee_size' => [
                'problem' => 'current committees have fewer than 5, or more than 25, current members (they have '
                    . '15 to 22)',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('committee ', c.id, ' (', c.chamber, ' ', c.shortname, ')') AS item
                    FROM committees c
                    LEFT JOIN (SELECT committee_id, COUNT(*) AS n FROM committee_members WHERE date_ended IS NULL
                        GROUP BY committee_id) members ON members.committee_id = c.id
                    WHERE
                        c.parent_id IS NULL AND c.date_ended IS NULL AND
                        (COALESCE(members.n, 0) < 5 OR members.n > 25)",
            ],

            'committee_chairs' => [
                'problem' => 'committees have more than one current chair',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('committee ', c.id, ' (', c.chamber, ' ', c.shortname, ')') AS item
                    FROM committee_members cm JOIN committees c ON c.id = cm.committee_id
                    WHERE cm.date_ended IS NULL AND cm.position = 'chair'
                    GROUP BY cm.committee_id
                    HAVING COUNT(*) > 1",
            ],

            'seats' => [
                'problem' => 'chambers have more current legislators than seats, or more than five vacancies',
                'level' => self::NOTICE,
                'sql' => "SELECT chambers.chamber AS item
                    FROM (SELECT 'house' AS chamber, 100 AS seats UNION ALL SELECT 'senate', 40) chambers
                    LEFT JOIN (SELECT t.chamber, COUNT(DISTINCT t.person_id) AS n FROM terms t
                        WHERE $current_term GROUP BY t.chamber) current ON current.chamber = chambers.chamber
                    WHERE COALESCE(current.n, 0) > chambers.seats OR COALESCE(current.n, 0) < chambers.seats - 5",
            ],

            /*
             * ---- Bills -------------------------------------------------------------------------
             */

            'bills_in_progress_after_session' => [
                'problem' => 'bills from sessions whose outcomes are final are still in progress (still in '
                    . 'committee, or, for joint resolutions, passed by only their own chamber)',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({final}) AND
                        b.outcome IS NULL AND (
                            b.status IN ($in_committee) OR
                            (LEFT(b.number, 2) IN ('hb', 'sb') AND
                                b.status IN ('passed house', 'passed senate', 'passed')) OR
                            (LEFT(b.number, 2) = 'hj' AND b.status = 'passed house') OR
                            (LEFT(b.number, 2) = 'sj' AND b.status = 'passed senate')
                        )",
            ],

            'bill_chamber' => [
                'problem' => 'bills are recorded in the other chamber from the one their number says',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({sessions}) AND
                        b.chamber <> IF(LEFT(b.number, 1) = 'h', 'house', 'senate')",
            ],

            'bill_dates' => [
                'problem' => 'bills are dated well outside their session (more than 15 months before it, more than '
                    . '60 days after it adjourned, or in the future)',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({sessions}) AND (
                            -- Bills continued from the year before keep their dates.
                            b.date_introduced < s.date_started - INTERVAL 15 MONTH OR
                            b.date_introduced > s.date_ended + INTERVAL 60 DAY OR
                            b.date_introduced > CURDATE()
                        )",
            ],

            'bill_outcome_contradicts_status' => [
                'problem' => 'bills\' outcomes contradict their statuses',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({sessions}) AND (
                            (b.outcome = 'passed' AND b.status IN ($failed)) OR
                            (b.outcome = 'failed' AND b.status IN ($passed, 'passed', 'passed house', 'passed senate'))
                        )",
            ],

            'bill_incorporated_elsewhere' => [
                'problem' => 'bills are incorporated into a bill that doesn\'t exist, or is from another session',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b
                    JOIN sessions s ON s.id = b.session_id
                    LEFT JOIN bills into_bill ON into_bill.id = b.incorporated_into
                    WHERE
                        b.session_id IN ({sessions}) AND
                        b.incorporated_into IS NOT NULL AND
                        (into_bill.id IS NULL OR into_bill.session_id <> b.session_id)",
            ],

            'copatron_count' => [
                'problem' => 'bills\' copatron counts (bills.copatrons) differ from their copatrons (copatrons.php '
                    . 'counts those it couldn\'t identify, too, and logs them)',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b
                    JOIN sessions s ON s.id = b.session_id
                    LEFT JOIN (SELECT bill_id, COUNT(*) AS n FROM bills_copatrons
                        WHERE bill_id IN (SELECT id FROM bills WHERE session_id IN ({sessions}))
                        GROUP BY bill_id) copatrons ON copatrons.bill_id = b.id
                    WHERE
                        b.session_id IN ({sessions}) AND
                        COALESCE(b.copatrons, 0) <> COALESCE(copatrons.n, 0)",
            ],

            'copatron_is_chief_patron' => [
                'problem' => 'bills list their chief patron as a copatron, too',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b
                    JOIN sessions s ON s.id = b.session_id
                    JOIN bills_copatrons bc ON bc.bill_id = b.id AND bc.legislator_id = b.chief_patron_id
                    WHERE b.session_id IN ({sessions})",
            ],

            'copatron_not_serving' => [
                'problem' => 'bills have a copatron who wasn\'t serving during their session',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT($bill, ': person ', bc.legislator_id) AS item
                    FROM bills_copatrons bc
                    JOIN bills b ON b.id = bc.bill_id
                    JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({sessions}) AND
                        NOT " . $served('bc.legislator_id', 's'),
            ],

            'patron_not_serving' => [
                'problem' => 'bills have a chief patron who wasn\'t serving during their session',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({sessions}) AND
                        NOT " . $served('b.chief_patron_id', 's'),
            ],

            'status_in_another_session' => [
                'problem' => 'bills have status history recorded under another session',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills b JOIN sessions s ON s.id = b.session_id
                    WHERE
                        b.session_id IN ({sessions}) AND
                        EXISTS (SELECT 1 FROM bills_status bs
                            WHERE bs.bill_id = b.id AND bs.session_id <> b.session_id)",
            ],

            'status_in_future' => [
                'problem' => 'bills have status history dated in the future',
                'level' => self::NOTICE,
                'sql' => "SELECT DISTINCT $bill AS item
                    FROM bills_status bs
                    JOIN bills b ON b.id = bs.bill_id
                    JOIN sessions s ON s.id = b.session_id
                    WHERE
                        bs.session_id IN ({sessions}) AND
                        bs.date > CURDATE() + INTERVAL 1 DAY",
            ],

            'impact_statement_duplicated' => [
                'problem' => 'fiscal impact statements are stored more than once (see RsMachine\\ImpactStatements)',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT($bill, ' ', fis.lis_id) AS item
                    FROM fiscal_impact_statements fis
                    JOIN bills b ON b.id = fis.bill_id
                    JOIN sessions s ON s.id = b.session_id
                    WHERE b.session_id IN ({sessions})
                    GROUP BY fis.bill_id, fis.lis_id
                    HAVING COUNT(*) > 1",
            ],

            'narratives_duplicated' => [
                'problem' => 'bills have more than one current narrative',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills_status_narratives n
                    JOIN bills b ON b.id = n.bill_id
                    JOIN sessions s ON s.id = b.session_id
                    WHERE n.current = 'y'
                    GROUP BY n.bill_id
                    HAVING COUNT(*) > 1",
            ],

            'narratives_stale' => [
                'problem' => 'bills\' current narratives were written more than a day before their latest status '
                    . 'was recorded (cleanup.php retires them hourly)',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills_status_narratives n
                    JOIN bills b ON b.id = n.bill_id
                    JOIN sessions s ON s.id = b.session_id
                    WHERE
                        n.session_id IN ({sessions}) AND
                        n.current = 'y' AND
                        n.date_created < (
                            SELECT MAX(bs.date_created) FROM bills_status bs
                            WHERE bs.bill_id = n.bill_id AND bs.translation IS NOT NULL
                        ) - INTERVAL 1 DAY",
            ],

            'narratives_predate_final_outcome' => [
                'problem' => 'interesting bills\' current narratives were written before their session\'s outcomes '
                    . 'were final, more than a week ago',
                'level' => self::NOTICE,
                'sql' => "SELECT $bill AS item
                    FROM bills_status_narratives n
                    JOIN bills b ON b.id = n.bill_id
                    JOIN sessions s ON s.id = b.session_id
                    JOIN ({narratives_final}) final ON final.session_id = b.session_id
                    WHERE
                        n.current = 'y' AND
                        b.interestingness >= 20 AND
                        n.date_created < final.final",
            ],

            /*
             * ---- Votes -------------------------------------------------------------------------
             */

            'vote_committee_in_other_chamber' => [
                'problem' => 'votes are recorded as committee votes of a committee of the other chamber',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('vote ', v.lis_id) AS item
                    FROM votes v JOIN committees c ON c.id = v.committee_id
                    WHERE v.session_id IN ({sessions}) AND c.chamber <> v.chamber",
            ],

            'voter_not_serving' => [
                'problem' => 'votes in the past year record the vote of someone not serving in that chamber that day',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('vote ', v.lis_id, ': person ', rv.representative_id) AS item
                    FROM votes v
                    JOIN representatives_votes rv ON rv.vote_id = v.id
                    WHERE
                        v.date >= CURDATE() - INTERVAL 1 YEAR AND
                        NOT EXISTS (
                            SELECT 1 FROM terms t
                            WHERE
                                t.person_id = rv.representative_id AND
                                t.chamber = v.chamber AND
                                t.date_started <= v.date AND
                                (t.date_ended IS NULL OR t.date_ended >= v.date)
                        )",
            ],

            /*
             * ---- Legislators -------------------------------------------------------------------
             */

            'person_without_term' => [
                'problem' => 'people have no term, so the website lists them as current legislators, without a photo',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('person ', p.id, ' (', p.shortname, ')') AS item
                    FROM people p
                    WHERE NOT EXISTS (SELECT 1 FROM terms t WHERE t.person_id = p.id)",
            ],

            'term_without_person' => [
                'problem' => 'terms belong to nobody',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('term ', t.id) AS item
                    FROM terms t LEFT JOIN people p ON p.id = t.person_id
                    WHERE p.id IS NULL",
            ],

            'term_ends_before_it_starts' => [
                'problem' => 'terms end before they start',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('term ', t.id) AS item
                    FROM terms t
                    WHERE t.date_ended < t.date_started",
            ],

            'terms_overlap' => [
                'problem' => 'people have terms that overlap (by more than the day one ends and the next begins)',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('person ', p.id, ' (', p.shortname, '): terms ', a.id, ' and ', b.id) AS item
                    FROM terms a
                    JOIN terms b ON b.person_id = a.person_id AND b.id > a.id
                    JOIN people p ON p.id = a.person_id
                    WHERE
                        a.date_started < COALESCE(b.date_ended, '9999-12-31') AND
                        b.date_started < COALESCE(a.date_ended, '9999-12-31')",
            ],

            'lis_id_in_two_current_terms' => [
                'problem' => 'LIS member IDs are held by more than one current term, so a legislator was added twice',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT(t.chamber, ' ', t.lis_id) AS item
                    FROM terms t
                    WHERE $current_term
                    GROUP BY t.chamber, t.lis_id
                    HAVING COUNT(*) > 1",
            ],

            'person_in_two_current_terms' => [
                'problem' => 'people have more than one current term',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('person ', p.id, ' (', p.shortname, ')') AS item
                    FROM terms t JOIN people p ON p.id = t.person_id
                    WHERE $current_term
                    GROUP BY t.person_id
                    HAVING COUNT(*) > 1",
            ],

            'district_in_two_current_terms' => [
                'problem' => 'districts have more than one current legislator',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT(t.chamber, ' district ', t.district_id) AS item
                    FROM terms t
                    WHERE $current_term
                    GROUP BY t.chamber, t.district_id
                    HAVING COUNT(*) > 1",
            ],

            /*
             * ---- Committees --------------------------------------------------------------------
             */

            'committee_member_not_serving' => [
                'problem' => 'current committee memberships are held by people not serving in that chamber (a '
                    . 'term\'s ID stored in place of a person\'s, or a membership not ended when its member left)',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('committee member ', cm.id, ' (person ', cm.representative_id, ')') AS item
                    FROM committee_members cm JOIN committees c ON c.id = cm.committee_id
                    WHERE
                        cm.date_ended IS NULL AND
                        NOT EXISTS (
                            SELECT 1 FROM terms t
                            WHERE t.person_id = cm.representative_id AND t.chamber = c.chamber AND $current_term
                        )",
            ],

            'member_of_ended_committee' => [
                'problem' => 'current committee memberships are of committees that have ended',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('committee member ', cm.id, ' (committee ', c.id, ')') AS item
                    FROM committee_members cm JOIN committees c ON c.id = cm.committee_id
                    WHERE cm.date_ended IS NULL AND c.date_ended IS NOT NULL",
            ],

            'subcommittee_parent' => [
                'problem' => 'subcommittees belong to a committee that doesn\'t exist, is itself a subcommittee, '
                    . 'or is in the other chamber',
                'level' => self::NOTICE,
                'sql' => "SELECT CONCAT('committee ', c.id, ' (', c.chamber, ' ', c.shortname, ')') AS item
                    FROM committees c LEFT JOIN committees parent ON parent.id = c.parent_id
                    WHERE
                        c.parent_id IS NOT NULL AND
                        c.date_ended IS NULL AND
                        (parent.id IS NULL OR parent.parent_id IS NOT NULL OR parent.chamber <> c.chamber)",
            ],
        ];
    }

    /**
     * The sessions that checks cover, for their placeholders.
     *
     * @return array<string, string> Each placeholder ("{sessions}") and what replaces it.
     */
    public static function placeholders(PDO $dbh, int $current_session_id, DateTimeInterface $today): array
    {
        $today = DateTimeImmutable::createFromInterface($today)->setTime(0, 0);
        $week_ago = $today->modify('-7 days');

        $stmt = $dbh->prepare(
            'SELECT id, lis_id, date_ended FROM sessions WHERE year >= :year AND date_started <= :today ORDER BY id'
        );
        $stmt->execute([':year' => (int) $today->format('Y') - self::YEARS, ':today' => $today->format('Y-m-d')]);

        $sessions = [];
        $final = [];
        $final_regular = [];
        $narratives_final = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $sessions[] = $id;
            $date_ended = is_string($row['date_ended']) ? $row['date_ended'] : null;
            if (SessionPhase::determine($date_ended, $today)->phase === SessionPhase::FINAL) {
                $final[] = $id;
                if (preg_match('/^\d\d1$/', (string) $row['lis_id'])) {
                    $final_regular[] = $id;
                }
            }
            $phase = SessionPhase::determine($date_ended, $week_ago);
            if ($phase->phase === SessionPhase::FINAL && $phase->staleBefore() !== null) {
                $narratives_final[] = 'SELECT ' . $id . ' AS session_id, ' . $dbh->quote($phase->staleBefore())
                    . ' AS final';
            }
        }

        // No session has an ID of 0, so a list of none matches nothing.
        $list = static fn(array $ids): string => $ids === [] ? '0' : implode(', ', $ids);

        return [
            '{sessions}' => $list($sessions),
            '{final}' => $list($final),
            '{final_regular}' => $list($final_regular),
            '{current}' => (string) $current_session_id,
            '{narratives_final}' => $narratives_final === []
                ? "SELECT 0 AS session_id, '1000-01-01' AS final"
                : implode(' UNION ALL ', $narratives_final),
        ];
    }

    /**
     * Run a check.
     *
     * @param array<string, string> $placeholders From placeholders().
     * @return list<string> The offending records' items, sorted.
     */
    public static function run(PDO $dbh, string $sql, array $placeholders): array
    {
        $stmt = $dbh->query(strtr($sql, $placeholders));
        if ($stmt === false) {
            throw new RuntimeException((string) ($dbh->errorInfo()[2] ?? 'the query failed'));
        }
        $items = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $items = array_values(array_unique(array_map(strval(...), $items)));
        sort($items);

        return $items;
    }

    /**
     * @param list<string> $values
     */
    private static function quoted(array $values): string
    {
        return "'" . implode("', '", $values) . "'";
    }
}
