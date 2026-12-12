<?php

declare(strict_types=1);

namespace RsMachine;

use PDO;
use RuntimeException;

/**
 * Stores the bills on each chamber's floor calendars, today's and upcoming, in `calendars`, for
 * cron/tasks/floor_calendars.php, from LIS's Calendar API: GetCalendarListAsync lists a session's
 * calendars, and GetCalendarsByIdAsync gives each one's bills.
 *
 * A chamber can have more than one calendar on a day (CalendarNumber; 23 of 2026's 92 days with
 * a calendar had two). Each lists its bills in categories ("Senate Bills on Third Reading"), and
 * `sequence` is a bill's place in the whole calendar. A bill can be listed in more than one
 * category. The "Order of Business" category lists no legislation, and is left out.
 *
 * The API must be given LIS's session ID (sessions.lis_api_id), not ours.
 */
final class FloorCalendars
{
    private const string LIST_API = 'https://lis.virginia.gov/Calendar/api/GetCalendarListAsync';
    private const string CALENDAR_API = 'https://lis.virginia.gov/Calendar/api/GetCalendarsByIdAsync';

    /** LIS's chamber codes, and ours. */
    public const array CHAMBERS = ['H' => 'house', 'S' => 'senate'];

    /** The length of calendars.category. */
    private const int CATEGORY_LENGTH = 120;

    /**
     * Both chambers' calendars from today on, each with its bills.
     *
     * @return list<array<string,mixed>> Calendars as GetCalendarsByIdAsync returns them.
     * @throws RuntimeException If any request fails, so that the stored calendars are kept rather
     *                          than replaced by an incomplete set.
     */
    public static function fetch(string $lisKey, string $lisApiSessionId, string $today): array
    {
        $calendars = [];
        foreach (array_keys(self::CHAMBERS) as $chamber) {
            $list = self::get($lisKey, self::LIST_API . '?' . http_build_query([
                'sessionID'   => $lisApiSessionId,
                'chamberCode' => $chamber,
            ]));
            foreach (self::upcoming($list['Calendars'] ?? [], $today) as $listed) {
                $calendar = self::get($lisKey, self::CALENDAR_API . '?' . http_build_query([
                    'calendarID' => $listed['CalendarID'],
                ]));
                if (!isset($calendar['Calendars'][0]) || !is_array($calendar['Calendars'][0])) {
                    throw new RuntimeException('LIS returned no calendar ' . $listed['CalendarID']);
                }
                $calendars[] = $calendar['Calendars'][0];
            }
        }

        return $calendars;
    }

    /**
     * The public calendars in a list (GetCalendarListAsync's Calendars) from today on.
     *
     * @param array<int,mixed> $calendars
     * @param string $today The date in Virginia, e.g. "2026-02-10".
     * @return list<array<string,mixed>>
     */
    public static function upcoming(array $calendars, string $today): array
    {
        return array_values(array_filter(
            $calendars,
            static fn($calendar) => is_array($calendar)
                && ($calendar['IsPublic'] ?? false) === true
                && isset($calendar['CalendarID'])
                && self::date($calendar) !== null
                && self::date($calendar) >= $today
        ));
    }

    /**
     * A calendar's bills, as rows of `calendars`, in the calendar's order, and the numbers of those
     * that aren't in the database (LIS lists new bills hours before BILLS.CSV does).
     *
     * @param array<string,mixed> $calendar One of GetCalendarsByIdAsync's Calendars.
     * @param array<int,int>      $billIds  Bills' IDs, by LIS legislation ID.
     * @return array{rows: list<array{date:string,chamber:string,calendar_number:int,bill_id:int,
     *     category:?string,sequence:int}>, unknown: list<string>}
     */
    public static function rows(array $calendar, array $billIds): array
    {
        $date = self::date($calendar);
        $chamber = self::CHAMBERS[$calendar['ChamberCode'] ?? ''] ?? null;
        if ($date === null || $chamber === null) {
            return ['rows' => [], 'unknown' => []];
        }

        $categories = array_filter($calendar['CalendarCategories'] ?? [], is_array(...));
        usort($categories, static fn($a, $b) => ($a['Sequence'] ?? 0) <=> ($b['Sequence'] ?? 0));

        $rows = [];
        $unknown = [];
        $listed = [];
        $sequence = 0;
        foreach ($categories as $category) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) ($category['Description'] ?? '')));
            $name = $name === '' ? null : mb_substr($name, 0, self::CATEGORY_LENGTH);

            $agendas = array_filter($category['Agendas'] ?? [], is_array(...));
            usort($agendas, static fn($a, $b) => ($a['Sequence'] ?? 0) <=> ($b['Sequence'] ?? 0));
            foreach ($agendas as $agenda) {
                $lisId = (int) ($agenda['LegislationID'] ?? 0);
                $hidden = ($agenda['IsHidden'] ?? false) === true || ($agenda['IsActive'] ?? true) === false;
                if ($lisId <= 0 || $hidden) {
                    continue;
                }
                if (!isset($billIds[$lisId])) {
                    $unknown[] = (string) ($agenda['LegislationNumber'] ?? $lisId);
                    continue;
                }
                $key = $lisId . ' ' . $name;
                if (isset($listed[$key])) {
                    continue;
                }
                $listed[$key] = true;
                $rows[] = [
                    'date'            => $date,
                    'chamber'         => $chamber,
                    'calendar_number' => max(1, (int) ($calendar['CalendarNumber'] ?? 1)),
                    'bill_id'         => $billIds[$lisId],
                    'category'        => $name,
                    'sequence'        => ++$sequence,
                ];
            }
        }

        return ['rows' => $rows, 'unknown' => array_values(array_unique($unknown))];
    }

    /**
     * Make the stored calendars from today on match these, so that a calendar or a bill that LIS
     * removes is removed here too.
     *
     * @param list<array<string,mixed>> $calendars Both chambers' calendars from today on, as
     *                                             fetch() returns them.
     * @return array{calendars:int, bills:int, unknown:list<string>} How many calendars and bills
     *     were stored, and the numbers of the bills that aren't in the database.
     */
    public static function apply(PDO $dbh, int $sessionId, array $calendars, string $today): array
    {
        $stmt = $dbh->prepare('SELECT lis_id, id FROM bills WHERE session_id = ? AND lis_id IS NOT NULL');
        $stmt->execute([$sessionId]);
        $billIds = array_map(intval(...), $stmt->fetchAll(PDO::FETCH_KEY_PAIR));

        $rows = [];
        $unknown = [];
        foreach ($calendars as $calendar) {
            $result = self::rows($calendar, $billIds);
            array_push($rows, ...$result['rows']);
            array_push($unknown, ...$result['unknown']);
        }

        $dbh->beginTransaction();
        try {
            $dbh->prepare('DELETE FROM calendars WHERE session_id = ? AND date >= ?')
                ->execute([$sessionId, $today]);
            $insert = $dbh->prepare('INSERT INTO calendars
                    (session_id, date, chamber, calendar_number, bill_id, category, sequence, date_created)
                VALUES (:session_id, :date, :chamber, :calendar_number, :bill_id, :category, :sequence, NOW())');
            foreach ($rows as $row) {
                $insert->execute([':session_id' => $sessionId, ...self::prefixed($row)]);
            }
            $dbh->commit();
        } catch (\Throwable $e) {
            $dbh->rollBack();
            throw $e;
        }

        return [
            'calendars' => count($calendars),
            'bills'     => count(array_unique(array_column($rows, 'bill_id'))),
            'unknown'   => array_values(array_unique($unknown)),
        ];
    }

    /** A calendar's date ("2026-02-10"), or null if it has none. */
    private static function date(array $calendar): ?string
    {
        $date = substr((string) ($calendar['CalendarDate'] ?? ''), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function prefixed(array $row): array
    {
        $prefixed = [];
        foreach ($row as $column => $value) {
            $prefixed[':' . $column] = $value;
        }

        return $prefixed;
    }

    /**
     * A request to LIS's API, decoded. An HTTP 204 (LIS has none) is an empty response.
     *
     * @return array<string,mixed>
     * @throws RuntimeException
     */
    private static function get(string $lisKey, string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'WebAPIKey: ' . $lisKey],
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 60,
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            throw new RuntimeException('the request for ' . $url . ' failed with “' . curl_error($ch) . '”');
        }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($status === 204) {
            return [];
        }
        if ($status !== 200) {
            throw new RuntimeException($url . ' returned an HTTP ' . $status);
        }
        $decoded = json_decode((string) $response, true);
        if (!is_array($decoded)) {
            throw new RuntimeException($url . ' returned something other than JSON');
        }

        return $decoded;
    }
}
