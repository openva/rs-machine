<?php

declare(strict_types=1);

namespace RsMachine;

use PDO;
use RuntimeException;

/**
 * Keeps the committees table in step with LIS's list of the session's committees and
 * subcommittees (the Committee API's getcommitteelistasync), for cron/tasks/committees.php: adding
 * those we lack, updating the names of those we have, reopening any LIS lists again, and ending
 * those it no longer lists.
 *
 * A committee is identified by its chamber and its LIS number: "H14" is the House's committee 14
 * (lis_id 14), and "H14003" its subcommittee 3 (lis_id 14003, with parent_id the ID of H14's row).
 * LIS reuses subcommittees' numbers when a committee reorganizes its subcommittees, so a
 * subcommittee's name can change from one session to the next.
 *
 * meeting_time is LIS's note of when and where a committee meets ("Friday, 9:00 a.m., House
 * Committee Room B-205, General Assembly Building"), which the website shows as it is. The list
 * of committees omits it, so it's fetched from each committee's details.
 *
 * Shortnames are the website's URLs (/committee/house/natural-resources/), so a committee's is
 * never changed. A new committee's is made from its name; a new subcommittee gets none, as no
 * subcommittee has one.
 *
 * The API must be given LIS's session ID (sessions.lis_api_id), not ours: given ours, it returns
 * the committees of some long-past session. (In January 2026, utilities/committees.php did that,
 * and stored 2013's committees.)
 */
final class Committees
{
    private const API = 'https://lis.virginia.gov/Committee/api/getcommitteelistasync';

    /** Each committee's details, including its meeting time, which the list omits. */
    private const DETAIL_API = 'https://lis.virginia.gov/Committee/api/getCommitteeByIdAsync';

    /** Fewer parent committees than this in a chamber means LIS's list isn't complete. */
    public const MINIMUM_PER_CHAMBER = 8;

    /**
     * The most of the open committees that a run may end, as a fraction. More than that means
     * LIS's list isn't complete (missing its subcommittees, say), not that the committees ended.
     */
    public const MAXIMUM_ENDED = 0.5;

    /**
     * Every committee and subcommittee LIS lists for a session, in both chambers, each with its
     * meeting time.
     *
     * The list leaves every committee's MeetingNote empty, so each is fetched from the committee's
     * details ("Friday, 9:00 a.m., House Committee Room B-205, General Assembly Building"; null if
     * LIS has none). If those can't be fetched, the committee has no MeetingNote at all, meaning
     * its meeting time is unknown, and the one stored is kept.
     *
     * @return list<array<string,mixed>> As the API returns them.
     * @throws RuntimeException If a request for the list fails.
     */
    public static function fetch(string $lisKey, string $lisApiSessionId): array
    {
        $committees = [];
        foreach (['H', 'S'] as $chamber) {
            $url = self::API . '?' . http_build_query([
                'sessionID'            => $lisApiSessionId,
                'chamberCode'          => $chamber,
                'includeSubCommittees' => 'true',
            ]);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Accept: application/json', 'WebAPIKey: ' . $lisKey],
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT        => 60,
            ]);
            $response = curl_exec($ch);
            if ($response === false) {
                throw new RuntimeException('the request for ' . $chamber . ' committees failed with “'
                    . curl_error($ch) . '”');
            }
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($http_code != 200) {
                throw new RuntimeException('LIS returned an HTTP ' . $http_code . ' for ' . $chamber
                    . ' committees');
            }
            $data = json_decode((string) $response, true);
            if (!is_array($data) || ($data['Success'] ?? false) !== true || !is_array($data['Committees'] ?? null)) {
                throw new RuntimeException('LIS’s list of ' . $chamber . ' committees was invalid');
            }
            array_push($committees, ...$data['Committees']);
        }

        foreach ($committees as $i => $committee) {
            unset($committees[$i]['MeetingNote']);
            if (!isset($committee['CommitteeID'])) {
                continue;
            }
            $ch = curl_init(self::DETAIL_API . '?' . http_build_query([
                'id'        => $committee['CommitteeID'],
                'sessionID' => $lisApiSessionId,
            ]));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Accept: application/json', 'WebAPIKey: ' . $lisKey],
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT        => 30,
            ]);
            $response = curl_exec($ch);
            $data = $response === false || curl_getinfo($ch, CURLINFO_HTTP_CODE) != 200
                ? null
                : json_decode((string) $response, true);
            $details = $data['Committees'][0] ?? null;
            if (is_array($details) && ($details['CommitteeID'] ?? null) === $committee['CommitteeID']) {
                $committees[$i]['MeetingNote'] = $details['MeetingNote'] ?? null;
            }
            // About 100 committees, so this takes about 20 seconds.
            usleep(100000);
        }

        return $committees;
    }

    /**
     * A committee from the API, as the fields of committees we take from LIS, or null if it isn't
     * one we can use (a number we can't read, or one that LIS says has ended). meeting_time is
     * left out if the committee has no MeetingNote at all, since it's unknown (see fetch()).
     *
     * @param array<string,mixed> $committee
     * @return array{chamber:string,lis_id:int,parent_lis_id:?int,name:string,meeting_time?:?string}|null
     */
    public static function fromLis(array $committee, string $today): ?array
    {
        $number = (string) ($committee['CommitteeNumber'] ?? '');
        if (preg_match('/^([HS])(\d{2})(\d{3})?$/', $number, $match) !== 1) {
            return null;
        }
        $end = $committee['EffectiveEndDate'] ?? null;
        if (is_string($end) && $end !== '' && substr($end, 0, 10) <= $today) {
            return null;
        }

        // Subcommittees are named "HAPP     Sub: Compensation  and Retirement".
        $name = preg_replace('/^[A-Z]+\s+Sub:\s*/', '', (string) ($committee['Name'] ?? ''));
        $name = trim((string) preg_replace('/\s+/', ' ', (string) $name));
        if ($name === '') {
            return null;
        }

        $sub = isset($match[3]) && $match[3] !== '';
        $parsed = [
            'chamber'       => $match[1] === 'H' ? 'house' : 'senate',
            'lis_id'        => (int) ($sub ? $match[2] . $match[3] : $match[2]),
            'parent_lis_id' => $sub ? (int) $match[2] : null,
            'name'          => $name,
        ];
        if (array_key_exists('MeetingNote', $committee)) {
            $meeting_time = trim((string) preg_replace('/\s+/', ' ', (string) $committee['MeetingNote']));
            $parsed['meeting_time'] = $meeting_time === '' ? null : $meeting_time;
        }
        return $parsed;
    }

    /**
     * What must change for the stored committees to agree with LIS's.
     *
     * @param list<array{chamber:string,lis_id:int,parent_lis_id:?int,name:string,meeting_time?:?string}> $listed
     *        LIS's committees, from fromLis().
     * @param list<array<string,mixed>> $stored Every row of committees (id, lis_id, parent_id,
     *        chamber, name, shortname, meeting_time, date_ended).
     * @return array{insert:list<array<string,mixed>>,update:array<int,array<string,mixed>>,end:list<int>}
     *         Rows to add, parents first, each with its parent's chamber and lis_id rather than its
     *         ID (which a new parent doesn't have yet); columns to set, by ID; and IDs to end.
     */
    public static function changes(array $listed, array $stored): array
    {
        $by_id = [];
        foreach ($stored as $row) {
            $by_id[(int) $row['id']] = $row;
        }

        // Each stored committee by its key, preferring an open row to an ended one, then the newest.
        $by_key = [];
        foreach ($by_id as $id => $row) {
            $key = self::storedKey($row, $by_id);
            if ($key === null) {
                continue;
            }
            $current = $by_key[$key] ?? null;
            if (
                $current === null
                || ($current['date_ended'] !== null && $row['date_ended'] === null)
                || (($current['date_ended'] === null) === ($row['date_ended'] === null) && $id > (int) $current['id'])
            ) {
                $by_key[$key] = $row;
            }
        }

        $shortnames = [];
        foreach ($stored as $row) {
            if ($row['shortname'] !== null && $row['shortname'] !== '') {
                $shortnames[$row['chamber']][] = $row['shortname'];
            }
        }

        $listed_keys = [];
        foreach ($listed as $committee) {
            $listed_keys[self::key($committee['chamber'], $committee['lis_id'], $committee['parent_lis_id'])] = true;
        }

        // Parents before subcommittees, so that a new parent is inserted before its subcommittees.
        usort($listed, static fn($a, $b) => [$a['parent_lis_id'] !== null, $a['chamber'], $a['lis_id']]
            <=> [$b['parent_lis_id'] !== null, $b['chamber'], $b['lis_id']]);

        $insert = [];
        $update = [];
        $kept = [];
        foreach ($listed as $committee) {
            // A subcommittee of a committee LIS doesn't list can't be placed.
            if (
                $committee['parent_lis_id'] !== null
                && !isset($listed_keys[self::key($committee['chamber'], $committee['parent_lis_id'], null)])
            ) {
                continue;
            }

            $key = self::key($committee['chamber'], $committee['lis_id'], $committee['parent_lis_id']);
            $row = $by_key[$key] ?? null;
            if ($row === null) {
                $shortname = null;
                if ($committee['parent_lis_id'] === null) {
                    $shortname = self::shortname($committee['name'], $shortnames[$committee['chamber']] ?? []);
                    $shortnames[$committee['chamber']][] = $shortname;
                }
                $insert[] = $committee + ['meeting_time' => null, 'shortname' => $shortname];
                continue;
            }

            $id = (int) $row['id'];
            $kept[$id] = true;
            $set = [];
            if ($row['name'] !== $committee['name']) {
                $set['name'] = $committee['name'];
            }
            if (array_key_exists('meeting_time', $committee) && $row['meeting_time'] !== $committee['meeting_time']) {
                $set['meeting_time'] = $committee['meeting_time'];
            }
            if ($row['date_ended'] !== null) {
                $set['date_ended'] = null;
            }
            if ($set !== []) {
                $update[$id] = $set;
            }
        }

        $end = [];
        foreach ($by_id as $id => $row) {
            if ($row['date_ended'] === null && !isset($kept[$id])) {
                $end[] = $id;
            }
        }

        return ['insert' => $insert, 'update' => $update, 'end' => $end];
    }

    /**
     * Makes the committees table agree with LIS's list, in one transaction.
     *
     * @param list<array<string,mixed>> $lisCommittees As fetch() returns them.
     * @param string $today        Today, as YYYY-MM-DD: when ended committees ended.
     * @param string $sessionStart When the session begins, as YYYY-MM-DD. A new committee
     *                             begins then, or today if the session has begun.
     * @param bool   $force        Whether to end more than MAXIMUM_ENDED of the open committees.
     * @return array{insert:list<array<string,mixed>>,update:array<int,array<string,mixed>>,end:list<int>}
     *         What was changed, as changes() describes it, with each inserted row's new id.
     * @throws RuntimeException If LIS's list looks incomplete, in which case nothing is changed.
     */
    public static function apply(
        PDO $dbh,
        array $lisCommittees,
        string $today,
        string $sessionStart,
        bool $force = false
    ): array {
        // A meeting time longer than the column would fail the whole transaction, so it's shortened.
        $length = (int) $dbh->query(
            "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'committees' AND COLUMN_NAME = 'meeting_time'"
        )->fetchColumn();

        $listed = [];
        foreach ($lisCommittees as $committee) {
            $parsed = self::fromLis($committee, $today);
            if ($parsed === null) {
                continue;
            }
            if (isset($parsed['meeting_time']) && $length > 0 && mb_strlen($parsed['meeting_time']) > $length) {
                $parsed['meeting_time'] = mb_strimwidth($parsed['meeting_time'], 0, $length, '…', 'UTF-8');
            }
            $listed[] = $parsed;
        }
        foreach (['house', 'senate'] as $chamber) {
            $count = count(array_filter($listed, static fn($c) => $c['chamber'] === $chamber
                && $c['parent_lis_id'] === null));
            if ($count < self::MINIMUM_PER_CHAMBER) {
                throw new RuntimeException('LIS listed only ' . $count . ' ' . $chamber . ' committees');
            }
        }

        $stored = $dbh->query(
            'SELECT id, lis_id, parent_id, chamber, name, shortname, meeting_time, date_ended FROM committees'
        )->fetchAll(PDO::FETCH_ASSOC);
        $changes = self::changes($listed, $stored);

        $open = count(array_filter($stored, static fn($row) => $row['date_ended'] === null));
        if (!$force && count($changes['end']) > $open * self::MAXIMUM_ENDED) {
            throw new RuntimeException('LIS’s list would end ' . count($changes['end']) . ' of the '
                . $open . ' open committees, so it may be incomplete; nothing was changed. If it '
                . 'is right, run php utilities/committees.php --force');
        }

        $started = max($today, $sessionStart);
        $dbh->beginTransaction();
        try {
            // The ID of each committee by its key, for placing new subcommittees.
            $ids = [];
            $by_id = [];
            foreach ($stored as $row) {
                $by_id[(int) $row['id']] = $row;
            }
            foreach ($stored as $row) {
                $key = self::storedKey($row, $by_id);
                if ($key !== null && ($row['date_ended'] === null || !isset($ids[$key]))) {
                    $ids[$key] = (int) $row['id'];
                }
            }
            // A reopened row is preferred to any other of the same key.
            foreach ($changes['update'] as $id => $set) {
                $key = self::storedKey($by_id[$id], $by_id);
                if ($key !== null) {
                    $ids[$key] = $id;
                }
            }

            $insert = $dbh->prepare(
                'INSERT INTO committees (lis_id, parent_id, name, shortname, chamber, meeting_time,
                    date_started, date_created)
                VALUES (:lis_id, :parent_id, :name, :shortname, :chamber, :meeting_time,
                    :date_started, NOW())'
            );
            foreach ($changes['insert'] as $i => $committee) {
                $parent_id = null;
                if ($committee['parent_lis_id'] !== null) {
                    $parent_id = $ids[self::key($committee['chamber'], $committee['parent_lis_id'], null)] ?? null;
                    if ($parent_id === null) {
                        throw new RuntimeException('found no committee for the parent of '
                            . $committee['chamber'] . ' subcommittee ' . $committee['lis_id']);
                    }
                }
                $insert->execute([
                    ':lis_id'       => $committee['lis_id'],
                    ':parent_id'    => $parent_id,
                    ':name'         => $committee['name'],
                    ':shortname'    => $committee['shortname'],
                    ':chamber'      => $committee['chamber'],
                    ':meeting_time' => $committee['meeting_time'],
                    ':date_started' => $started,
                ]);
                $id = (int) $dbh->lastInsertId();
                $changes['insert'][$i]['id'] = $id;
                $ids[self::key($committee['chamber'], $committee['lis_id'], $committee['parent_lis_id'])] = $id;
            }

            foreach ($changes['update'] as $id => $set) {
                $columns = implode(', ', array_map(static fn($column) => $column . ' = :' . $column, array_keys($set)));
                $dbh->prepare('UPDATE committees SET ' . $columns . ', date_modified = NOW() WHERE id = :id')
                    ->execute(array_combine(
                        array_map(static fn($column) => ':' . $column, array_keys($set)),
                        array_values($set)
                    ) + [':id' => $id]);
            }

            $end = $dbh->prepare('UPDATE committees SET date_ended = :today, date_modified = NOW() WHERE id = :id');
            foreach ($changes['end'] as $id) {
                $end->execute([':today' => $today, ':id' => $id]);
            }

            $dbh->commit();
        } catch (\Throwable $e) {
            $dbh->rollBack();
            throw $e;
        }

        return $changes;
    }

    /**
     * A shortname for a new committee, from its name, unlike any of the chamber's others:
     * "Health and Human Services" is "health-human-services".
     *
     * @param list<string> $taken
     */
    public static function shortname(string $name, array $taken): string
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_diff($words, ['and', 'the', 'of', 'on', 'for', 'committee']));
        $base = '';
        foreach ($words as $word) {
            $next = $base === '' ? $word : $base . '-' . $word;
            if (strlen($next) > 28) {
                break;
            }
            $base = $next;
        }
        if ($base === '') {
            $base = 'committee';
        }

        $shortname = $base;
        for ($n = 2; in_array($shortname, $taken, true); $n++) {
            $shortname = $base . '-' . $n;
        }
        return $shortname;
    }

    /**
     * A stored committee's number in LIS: "H02" for House Appropriations, and "H02001" for its
     * first subcommittee. fromLis() stores a subcommittee's lis_id as its parent's number and its
     * own run together (2001, from "H02001"), so a subcommittee's is padded to five digits.
     */
    public static function number(string $chamber, int $lisId, bool $subcommittee): string
    {
        return ($chamber === 'house' ? 'H' : 'S')
            . str_pad((string) $lisId, $subcommittee ? 5 : 2, '0', STR_PAD_LEFT);
    }

    private static function key(string $chamber, int $lisId, ?int $parentLisId): string
    {
        return $chamber . ':' . ($parentLisId === null ? '' : $parentLisId . ':') . $lisId;
    }

    /**
     * A stored committee's key, or null if it has no LIS number, or is a subcommittee whose parent
     * has none.
     *
     * @param array<string,mixed> $row
     * @param array<int,array<string,mixed>> $byId
     */
    private static function storedKey(array $row, array $byId): ?string
    {
        if ($row['lis_id'] === null) {
            return null;
        }
        $parent_lis_id = null;
        if ($row['parent_id'] !== null) {
            $parent = $byId[(int) $row['parent_id']] ?? null;
            if ($parent === null || $parent['lis_id'] === null) {
                return null;
            }
            $parent_lis_id = (int) $parent['lis_id'];
        }
        return self::key((string) $row['chamber'], (int) $row['lis_id'], $parent_lis_id);
    }
}
