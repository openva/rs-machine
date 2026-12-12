<?php

declare(strict_types=1);

namespace RsMachine;

use DateTimeImmutable;
use DateTimeInterface;
use PDO;

/**
 * Translates LIS's bill history entries ("Left in Finance", "Read third time and passed House
 * (96-Y 2-N)") into Richmond Sunlight's statuses ("failed committee", "passed house"), which
 * bills_status.translation stores and bills.status shows.
 *
 * These were a series of UPDATE ... LIKE queries in cleanup.php, written for LIS's CSV history,
 * which prefixed many entries with their chamber ("House: Left in Finance"). The LIS API doesn't,
 * so those queries stopped matching, and bills left in committee, passed by indefinitely, or tabled
 * were shown as still in committee. The rules here accept either form.
 *
 * Rules are tried in order, and the first match wins, as when each query only filled in rows that
 * an earlier one hadn't. Matching is case-insensitive, as it was in MariaDB.
 */
final class StatusTranslation
{
    /** An optional chamber prefix, from LIS's CSV history. */
    private const string PREFIX = '(?:(?:House|Senate): )?';

    /**
     * @return array<int, array{0: string, 1: string}> Pairs of [translation, regex].
     */
    private static function rules(): array
    {
        $p = self::PREFIX;

        return [
            ['introduced', "/^{$p}Prefiled /"],
            ['introduced', "/^{$p}Presented,? (?:and )?ordered printed/"],
            ['in subcommittee', "/^{$p}Assigned .*sub/"],
            ['in committee', '/^Referred to Committee/'],
            ['in committee', "/^{$p}Committee$/"],
            ['in committee', "/^{$p}Rereferred to/"],
            // A bill continued from the previous year's session, still in the committee it was
            // continued in. Without this, its status would be the previous session's "Continued to
            // 2027 in Rules", which is a committee failure.
            ['in committee', '/^Continued from /'],
            ['failed committee', "/^{$p}Left in /"],
            ['failed committee', "/^{$p}Tabled in /"],
            ['failed committee', "/^{$p}Passed by (?:in |indefinitely)/"],
            ['failed committee', '/Failed to report/'],
            ['failed committee', '/^Continued (?:with amendments )?to |^Continued pursuant to .* to \d{4}/'],
            ['failed committee', '/Stricken from docket/'],
            ['failed subcommittee', '/Subcommittee recommends passing by indefinitely/'],
            ['failed subcommittee', '/Subcommittee recommends laying on the table/'],
            ['failed subcommittee', '/Subcommittee failed to recommend reporting/'],
            ['failed subcommittee', '/Subcommittee recommends striking from the docket/'],
            ['failed subcommittee', '/Subcommittee recommends continuing/'],
            ['passed subcommittee', '/Subcommittee recommends reporting/'],
            ['incorporated', '/Incorporated/'],
            ['stricken', '/Stricken at (?:the )?request of (?:the )?patron/'],
            // Taken off the floor's calendar, which ends a bill: of the 133 bills with this in
            // sessions from 2006 to 2026, none did anything afterward.
            ['stricken', '/^Stricken from (?:the )?(?:House|Senate) calendar/'],
            ['passed committee', "/^{$p}(?:Reported from|Discharged from|Rereferred from) /"],
            ['passed house', '/and passed House|^Agreed to by House|^Passed House/'],
            ['failed house', '/engrossment refused by House/'],
            ['failed house', '/failed to pass in House$|defeated by House/'],
            ['passed senate', '/and passed Senate|^Agreed to by Senate|^Passed Senate/'],
            ['failed senate', '/^Failed to pass in Senate$|defeated by Senate/'],
            // A resolution taken up and rejected the day it was presented (HR188, 2016).
            ['failed house', '/^Rejected by House/'],
            ['failed senate', '/^Rejected by Senate/'],
            ['failed', '/^Failed to pass(?: from conference)?$|^Conference report rejected by /'],
            // The chambers agreed to different conference reports, so neither passed the bill.
            ['failed', '/^Different conference reports? agreed to by each chamber/'],
            ['enacted', '/^Enacted/'],
            // "Bill became law without Governor's signature, Chapter 828" (SB526, 2006).
            ['enacted', '/^Bill became law\b/'],
            ['signed by governor', '/Approved by Governor/'],
            ['signed by governor', "/Governor's recommendation adopted/"],
            ['vetoed by governor', '/Vetoed by Governor/'],
            ['passed', '/Signed by President/'],
            ['enacted', '/veto overridden/'],
        ];
    }

    /**
     * The bill that an incorporation names ("Incorporated by Finance (HB979-Watts)"), as Richmond
     * Sunlight stores bill numbers ("hb979"), or null when it names none.
     */
    public static function incorporatedInto(string $status): ?string
    {
        if (preg_match('/\b([HS](?:JR|B|J|R))\s*0*([1-9]\d*)\b/i', $status, $matches) !== 1) {
            return null;
        }

        return strtolower($matches[1] . $matches[2]);
    }

    /**
     * The status that a history entry represents, or null for one that doesn't change it (e.g.
     * "Read second time").
     *
     * A chapter of the Acts of Assembly ("Assigned Chapter 980 (effective 7/1/2026)") makes a bill
     * law, and is sometimes the only record that it became one: SB342 (2026) was returned to the
     * governor after the General Assembly rejected the governor's recommendation, and LIS records
     * no "Approved by Governor". But constitutional amendments are assigned chapters too, and a
     * resolution isn't enacted, so this is a bill's status only when $number says it's a bill.
     *
     * @param ?string $number The bill's number ("sb342"), if known.
     */
    public static function translate(string $status, ?string $number = null): ?string
    {
        // LIS doubles some spaces ("Continued  pursuant to House Rule 22 to 2027").
        $status = trim((string) preg_replace('/\s+/', ' ', $status));
        if (preg_match('/^Assigned Chapter/i', $status) === 1) {
            return $number !== null && preg_match('/^[hs]b\d/i', $number) === 1 ? 'enacted' : null;
        }
        foreach (self::rules() as [$translation, $pattern]) {
            if (preg_match($pattern . 'i', $status) === 1) {
                return $translation;
            }
        }
        return null;
    }

    /**
     * Whether a committee failure ("Continued to 2027 in Finance and Appropriations") is a motion
     * that failed, because the same committee reported the bill the same day.
     *
     * LIS records some motions that fail as though they'd happened. Senate committees' histories
     * have "Continued to 2027 in Finance and Appropriations", "Passed by indefinitely in Courts of
     * Justice" or "Failed to report from Courts of Justice with substitute" on the same day as
     * "Reported from" that committee, which is what the committee did.
     *
     * The report comes after the failed motion. When a committee reports a bill and then fails
     * it, the failure is real: SB476 (2026) was "Reported from Commerce and Labor with substitute",
     * then "Passed by indefinitely in Commerce and Labor", and went no further.
     *
     * @param string[] $later The bill's history entries from later the same day, in order.
     */
    public static function isFailedMotion(string $status, array $later): bool
    {
        $status = trim($status);
        $committee = self::failedIn($status);
        if ($committee === null) {
            return false;
        }
        $committee = preg_quote($committee, '/');
        return array_any($later, fn($other) => preg_match('/^' . self::PREFIX . 'Reported from ' . $committee . '(?:\s*$|\s*\(| with | and (?:re)?referred )/i', trim((string) $other)) === 1);
    }

    /**
     * The committee that a committee failure names ("Continued to 2027 in Finance and
     * Appropriations" → "Finance and Appropriations"), or null if the entry isn't one.
     */
    private static function failedIn(string $status): ?string
    {
        $status = trim($status);
        if (self::translate($status) !== 'failed committee') {
            return null;
        }
        // The committee: whatever follows the last "in" or "from", without "Committee" before it,
        // or an amendment or a vote tally after it.
        $pattern = '/^.*\b(?:in|from) (?:Committee )?(.+?)(?: with (?:a )?(?:substitute|amendments?))?\s*(?:\(.*)?$/i';
        if (preg_match($pattern, $status, $matches) !== 1) {
            return null;
        }

        return trim($matches[1]);
    }

    /**
     * The committee that a referral names ("Referred to Committee on Finance and Appropriations",
     * "Rereferred to Finance"), or null if the entry isn't one.
     */
    private static function referredTo(string $status): ?string
    {
        $pattern = '/^' . self::PREFIX . '(?:Referred to Committee (?:on|for) (?:the )?|Rereferred to )(.+?)\s*(?:\(.*)?$/i';
        if (preg_match($pattern, trim($status), $matches) !== 1) {
            return null;
        }

        return trim($matches[1]);
    }

    /**
     * Translate a session's history entries, leaving untranslated any committee failure that
     * turns out to be a motion that failed (see isFailedMotion()). Then set each of the session's
     * bills' status to that of its latest translated entry (see statusOf()).
     *
     * Every entry is translated again on every run, not only those without a translation: a
     * failure, because the entry recording that the committee reported the bill may arrive after
     * it, and the rest because the rules change. The importer that preceded these rules translated
     * "Bill text as passed House and Senate" as "passed house", though it records no action and is
     * sometimes reprinted months after a bill became law (SB200, 2006), and subcommittee
     * assignments as "assigned to subcommittee", which isn't a status.
     *
     * A bill with no translated entry is "introduced". (cleanup.php did this after translating, so
     * that every hour, each such bill's status was cleared here and set again there.)
     *
     * @param int[]|null $bill_ids Only these of the session's bills (by default, all of them), as
     *                             history.php does for the bills whose history it just stored.
     * @return int How many history entries' translations were changed.
     */
    public static function apply(PDO $dbh, int $session_id, ?array $bill_ids = null): int
    {
        [$only, $params] = self::onlyBills($bill_ids);
        if ($only === null) {
            return 0;
        }
        $params[':session_id'] = $session_id;

        $select = $dbh->prepare(
            'SELECT bills_status.id, bills_status.bill_id, bills.number, DATE(bills_status.date) AS day,
                bills_status.status, bills_status.translation
            FROM bills_status
            JOIN bills ON bills.id = bills_status.bill_id
            WHERE bills_status.session_id = :session_id' . $only . '
            ORDER BY bills_status.bill_id, bills_status.date, bills_status.id'
        );
        $select->execute($params);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);

        // Each bill's history entries, by day, in order.
        $days = [];
        foreach ($rows as $row) {
            $days[$row['bill_id'] . ' ' . $row['day']][] = (string) $row['status'];
        }

        $update = $dbh->prepare('UPDATE bills_status SET translation = :translation WHERE id = :id');
        $changed = 0;
        $position = [];
        foreach ($rows as $i => $row) {
            $key = $row['bill_id'] . ' ' . $row['day'];
            $position[$key] = ($position[$key] ?? -1) + 1;
            $later = array_slice($days[$key], $position[$key] + 1);
            $translation = self::translate((string) $row['status'], (string) $row['number']);
            if ($translation !== null && self::isFailedMotion((string) $row['status'], $later)) {
                $translation = null;
            }
            if ($translation === $row['translation']) {
                continue;
            }
            $update->bindValue(':translation', $translation, $translation === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $update->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
            $update->execute();
            $rows[$i]['translation'] = $translation;
            $changed++;
        }

        $histories = [];
        foreach ($rows as $row) {
            $histories[$row['bill_id']][] = $row;
        }

        $bills = $dbh->prepare('SELECT id, status FROM bills WHERE session_id = :session_id' . $only);
        $bills->execute($params);
        $set = $dbh->prepare('UPDATE bills SET status = :status WHERE id = :id');
        foreach ($bills->fetchAll(PDO::FETCH_ASSOC) as $bill) {
            $status = self::statusOf($histories[$bill['id']] ?? []) ?? 'introduced';
            if ($status === $bill['status']) {
                continue;
            }
            $set->execute([':status' => $status, ':id' => (int) $bill['id']]);
        }

        return $changed;
    }

    /** Statuses that mean a bill failed, and that it passed, for bills.outcome. */
    public const array FAILED = ['failed committee', 'failed', 'failed house', 'failed senate', 'vetoed by governor', 'stricken'];
    public const array PASSED = ['signed by governor', 'enacted'];

    /**
     * Set the outcome (bills.outcome, "passed" or "failed") of each of a session's bills whose
     * status says it passed or failed, and, if $clear, clear a "failed" outcome where the status
     * no longer says so (after a committee failure turns out to have been a failed motion, say).
     *
     * Once the session has adjourned (sessions.date_ended, see SessionPhase), a bill whose status
     * is still "introduced" failed too. This used to be done by cleanup.php, for the session
     * before the current one, by subtracting one from its ID, which a special session between them
     * made the wrong one, and the session just ended wasn't done at all.
     *
     * Past sessions shouldn't be cleared: a bill still in committee when a session ended failed,
     * and many such bills' outcomes say so, though their statuses don't.
     *
     * @param DateTimeInterface|null $today The date to judge whether the session has adjourned by
     *                                      (by default, today).
     * @param int[]|null $bill_ids Only these of the session's bills (by default, all of them).
     * @return int How many bills' outcomes were changed.
     */
    public static function setOutcomes(
        PDO $dbh,
        int $session_id,
        bool $clear = true,
        ?DateTimeInterface $today = null,
        ?array $bill_ids = null
    ): int {
        [$only, $params] = self::onlyBills($bill_ids);
        if ($only === null) {
            return 0;
        }
        $params[':session_id'] = $session_id;

        $failed_statuses = self::FAILED;
        $date_ended = $dbh->prepare('SELECT date_ended FROM sessions WHERE id = :session_id');
        $date_ended->execute([':session_id' => $session_id]);
        $date_ended = $date_ended->fetchColumn();
        $phase = SessionPhase::determine(
            is_string($date_ended) ? $date_ended : null,
            $today ?? new DateTimeImmutable('today')
        );
        if ($phase->phase !== SessionPhase::IN_SESSION) {
            $failed_statuses[] = 'introduced';
        }

        $failed = "'" . implode("', '", $failed_statuses) . "'";
        $passed = "'" . implode("', '", self::PASSED) . "'";
        $updates = [
            'outcome = "failed" WHERE status IN (' . $failed . ') AND (outcome IS NULL OR outcome = "passed")',
            'outcome = "passed" WHERE status IN (' . $passed . ') AND (outcome IS NULL OR outcome = "failed")',
        ];
        if ($clear) {
            $updates[] = 'outcome = NULL WHERE outcome = "failed" AND status NOT IN (' . $failed . ', ' . $passed . ')';
        }
        $changed = 0;
        foreach ($updates as $update) {
            $stmt = $dbh->prepare('UPDATE bills SET ' . $update . ' AND session_id = :session_id' . $only);
            $stmt->execute($params);
            $changed += $stmt->rowCount();
        }

        return $changed;
    }

    /**
     * A condition limiting a query to some bills, and its parameters: nothing, for all of them
     * (null), or null for none (an empty list), since there's then nothing to do.
     *
     * @param int[]|null $bill_ids
     * @return array{0: ?string, 1: array<string, int>}
     */
    private static function onlyBills(?array $bill_ids): array
    {
        if ($bill_ids === null) {
            return ['', []];
        }
        $params = [];
        foreach (array_values(array_unique(array_map(intval(...), $bill_ids))) as $i => $bill_id) {
            $params[':bill' . $i] = $bill_id;
        }
        if ($params === []) {
            return [null, []];
        }

        return [' AND bills.id IN (' . implode(', ', array_keys($params)) . ')', $params];
    }

    /**
     * A bill's status: the translation of its latest translated history entry, with two
     * exceptions.
     *
     * LIS records most committee actions with a date but no time (midnight), while the referral
     * that preceded one has a time, so it sorts after the action: HB244 (2026) was "Referred to
     * Committee on Finance and Appropriations" at 3:31 p.m., and "Continued to 2027 in Finance and
     * Appropriations" at midnight. So a referral to a committee doesn't count when the same
     * committee failed the bill that day. (Only a failure: a committee can report a bill that the
     * chamber rerefers to it.)
     *
     * A subcommittee's entries are often out of order too. A subcommittee's recommendation is
     * dated after its committee's action on it, so it doesn't count when a committee acted on the
     * bill that day: HB79 (2026) was "Continued to 2027 in General Laws" at 12:30 p.m., and
     * "Subcommittee recommends continuing to 2027" at 1:30 p.m. And LIS assigns some bills to a
     * subcommittee after a committee has failed them, or after they've passed or failed outright,
     * sometimes years after, so an assignment doesn't count when the bill had already left
     * committee for good: SB521 (2026) was "Continued to 2027 in Agriculture, Conservation and
     * Natural Resources" at midnight, and "Assigned HACNR sub: Water Usage" at 4:30 p.m.; SB1000
     * (2019) was "Left in Appropriations" in February, and assigned to one of its subcommittees in
     * May; HB1779 (2019) was approved by the governor in February 2019, and assigned to a
     * subcommittee in April 2022.
     *
     * And a chapter assignment doesn't count for a bill that was signed by the governor, which
     * says more.
     *
     * @param array<int, array{day: string, status: string, translation: ?string}> $history The
     *     bill's history entries, in order.
     */
    private static function statusOf(array $history): ?string
    {
        $signed = in_array('signed by governor', array_column($history, 'translation'), true);
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $entry = $history[$i];
            if ($entry['translation'] === null) {
                continue;
            }
            if ($signed && preg_match('/^Assigned Chapter/i', trim((string) $entry['status'])) === 1) {
                continue;
            }
            if (self::subcommitteeOvertaken($history, $i)) {
                continue;
            }
            $referred = self::referredTo((string) $entry['status']);
            if ($referred !== null && self::failedSameDay($history, $entry['day'], $referred)) {
                continue;
            }
            return (string) $entry['translation'];
        }

        return null;
    }

    /**
     * Whether a subcommittee's entry is out of date (see statusOf()): a recommendation on a day
     * when a committee acted on the bill, or an assignment after the bill failed committee, was
     * incorporated, or passed or failed outright.
     *
     * @param array<int, array{day: string, status: string, translation: ?string}> $history
     */
    private static function subcommitteeOvertaken(array $history, int $i): bool
    {
        $entry = $history[$i];
        if ($entry['translation'] === 'in subcommittee') {
            return in_array(
                self::statusOf(array_slice($history, 0, $i)),
                [...self::FAILED, ...self::PASSED, 'incorporated', 'passed'],
                true
            );
        }
        if (!in_array($entry['translation'], ['passed subcommittee', 'failed subcommittee'], true)) {
            return false;
        }
        return array_any($history, fn($other) => $other['day'] === $entry['day']
        && in_array($other['translation'], ['passed committee', 'failed committee'], true));
    }

    /**
     * Whether a bill's history has a failure, still translated as one, in a committee on a day.
     *
     * @param array<int, array{day: string, status: string, translation: ?string}> $history
     */
    private static function failedSameDay(array $history, string $day, string $committee): bool
    {
        return array_any($history, fn($entry) => $entry['day'] === $day
        && $entry['translation'] === 'failed committee'
        && strcasecmp((string) self::failedIn((string) $entry['status']), $committee) === 0);
    }
}
