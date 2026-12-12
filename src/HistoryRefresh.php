<?php

declare(strict_types=1);

namespace RsMachine;

use PDO;

/**
 * Which bills' histories to fetch again, though LIS's status for them hasn't changed.
 *
 * cron/history.php fetches a bill's history when LIS's status for the bill changes. Events that
 * don't change the status (a subcommittee's recommendation, say, and its vote) would wait for one
 * that does, and anything after a bill's last change of status would never arrive. So each run
 * also fetches a few bills' histories, those fetched longest ago, which covers every bill about
 * once a day.
 *
 * The bills being acted on today are the ones whose events matter most, so they're refetched more
 * often: those in committee every 20 minutes (see onTodaysAgenda() and dueToday()), and those on
 * the floor every 30 (see onTodaysCalendars() and dueOnTheFloor()).
 */
final class HistoryRefresh
{
    /** How old a bill's history may get, in seconds. */
    public const int MAX_AGE = 86400;

    /**
     * How many bills each run refetches. history.php runs 108 times a day, so this covers 4,320
     * bills a day; a session has about 3,600.
     */
    public const int PER_RUN = 40;

    /**
     * How old the history of a bill being acted on today may get, in seconds: a little under 20
     * minutes, so that every second run (10 minutes apart) refetches it, though runs' start times,
     * and so when each bill was fetched, vary by some seconds.
     */
    public const int TODAY_MAX_AGE = 1140;

    /**
     * How many bills being acted on today each run refetches, at most. In 2026, the Senate's
     * dockets listed at most 142 bills a day; at about 0.2 seconds a bill, this is under a minute
     * of history's 540-second timeout.
     */
    public const int TODAY_PER_RUN = 250;

    /**
     * How old the history of a bill on today's floor calendar may get, in seconds: a little under
     * 30 minutes, so that every third run refetches it (see TODAY_MAX_AGE).
     */
    public const int FLOOR_MAX_AGE = 1740;

    /**
     * How many bills on today's floor calendars each run refetches, at most. In 2026, the House's
     * calendar of March 12 listed 336, the most of any; at about 0.2 seconds a bill, this is about
     * 80 seconds of history's 540-second timeout.
     */
    public const int FLOOR_PER_RUN = 400;

    /**
     * The statuses of a bill that a committee may still act on. "passed committee" is among them
     * because a bill reported and referred to another committee ("Reported from Labor and Commerce
     * and referred to Appropriations") keeps that status while it waits for the second.
     */
    public const array AWAITING_COMMITTEE = [
        'introduced', 'in committee', 'in subcommittee', 'passed subcommittee', 'failed subcommittee',
        'passed committee',
    ];

    /**
     * The bills to refetch: those fetched longest ago, never-fetched first, of those older than
     * the maximum age.
     *
     * @param array<int,int> $lastFetched LIS legislation ID => when its history was last fetched.
     * @param int[]          $candidates  LIS legislation IDs of bills that may be refetched.
     * @return int[]
     */
    public static function due(
        array $lastFetched,
        array $candidates,
        int $now,
        int $limit = self::PER_RUN,
        int $maxAge = self::MAX_AGE
    ): array {
        $due = [];
        foreach ($candidates as $id) {
            $fetched = $lastFetched[$id] ?? 0;
            if ($now - $fetched >= $maxAge) {
                $due[$id] = $fetched;
            }
        }
        asort($due);

        return array_slice(array_keys($due), 0, max(0, $limit));
    }

    /**
     * The bills being acted on today, by LIS legislation ID: those on a committee's docket (the
     * Senate's, since the House publishes none through LIS), and those awaiting a House committee
     * that meets today, or one of whose subcommittees does.
     *
     * The House's are an approximation, broader than a docket: all of a committee's bills, not
     * only those it takes up. Subcommittees' meetings are stored under the subcommittee, but a
     * bill's committee (bills.last_committee_id) is always a full committee, so a subcommittee's
     * meeting counts for all of its committee's bills.
     *
     * @param string $date The date in Virginia, e.g. "2026-02-10" (the database's own clock is
     *                     UTC).
     * @return int[]
     */
    public static function onTodaysAgenda(PDO $dbh, int $session_id, string $date): array
    {
        $awaiting = [];
        foreach (self::AWAITING_COMMITTEE as $i => $status) {
            $awaiting[':status' . $i] = $status;
        }

        $stmt = $dbh->prepare('SELECT bills.lis_id
            FROM dockets
            JOIN bills ON bills.id = dockets.bill_id
            WHERE dockets.date = :docket_date AND bills.session_id = :docket_session
                AND bills.lis_id IS NOT NULL
            UNION
            SELECT bills.lis_id
            FROM meetings
            JOIN committees ON committees.id = meetings.committee_id
            JOIN bills ON bills.last_committee_id = IFNULL(committees.parent_id, committees.id)
            WHERE meetings.date = :meeting_date AND committees.chamber = "house"
                AND bills.session_id = :meeting_session AND bills.lis_id IS NOT NULL
                AND bills.status IN (' . implode(', ', array_keys($awaiting)) . ')');
        $stmt->execute([
            ':docket_date' => $date,
            ':docket_session' => $session_id,
            ':meeting_date' => $date,
            ':meeting_session' => $session_id,
            ...$awaiting,
        ]);

        return array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The bills on today's floor calendars, by LIS legislation ID (see RsMachine\FloorCalendars).
     *
     * @param string $date The date in Virginia, e.g. "2026-02-10".
     * @return int[]
     */
    public static function onTodaysCalendars(PDO $dbh, int $session_id, string $date): array
    {
        $stmt = $dbh->prepare('SELECT DISTINCT bills.lis_id
            FROM calendars
            JOIN bills ON bills.id = calendars.bill_id
            WHERE calendars.date = :date AND calendars.session_id = :session_id
                AND bills.lis_id IS NOT NULL');
        $stmt->execute([':date' => $date, ':session_id' => $session_id]);

        return array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The bills on today's floor calendars to refetch: those not fetched in the last 30 minutes or
     * so, fetched longest ago first.
     *
     * @param array<int,int> $lastFetched LIS legislation ID => when its history was last fetched.
     * @param int[]          $today       LIS legislation IDs of the bills on today's calendars.
     * @return int[]
     */
    public static function dueOnTheFloor(
        array $lastFetched,
        array $today,
        int $now,
        int $limit = self::FLOOR_PER_RUN,
        int $maxAge = self::FLOOR_MAX_AGE
    ): array {
        return self::due($lastFetched, $today, $now, $limit, $maxAge);
    }

    /**
     * The bills being acted on today to refetch: those not fetched in the last 20 minutes or so,
     * fetched longest ago first.
     *
     * @param array<int,int> $lastFetched LIS legislation ID => when its history was last fetched.
     * @param int[]          $today       LIS legislation IDs of the bills being acted on today.
     * @return int[]
     */
    public static function dueToday(
        array $lastFetched,
        array $today,
        int $now,
        int $limit = self::TODAY_PER_RUN,
        int $maxAge = self::TODAY_MAX_AGE
    ): array {
        return self::due($lastFetched, $today, $now, $limit, $maxAge);
    }
}
