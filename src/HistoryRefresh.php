<?php

declare(strict_types=1);

namespace RsMachine;

/**
 * Which bills' histories to fetch again, though LIS's status for them hasn't changed.
 *
 * cron/history.php fetches a bill's history when LIS's status for the bill changes. Events that
 * don't change the status (a subcommittee's recommendation, say, and its vote) would wait for one
 * that does, and anything after a bill's last change of status would never arrive. So each run
 * also fetches a few bills' histories, those fetched longest ago, which covers every bill about
 * once a day.
 *
 * The bills being acted on today, those on a committee's docket, are the ones whose events matter
 * most, so they're refetched every 20 minutes (see dueToday()).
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
