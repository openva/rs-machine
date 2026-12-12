<?php

declare(strict_types=1);

namespace RsMachine;

use DOMDocument;
use DOMXPath;
use PDO;
use RuntimeException;

/**
 * Stores the bills on the dockets of the House's committees and subcommittees, today's and the
 * coming week's, in `dockets`, for cron/tasks/house_dockets.php. LIS publishes only the Senate's
 * dockets (DOCKET.CSV, stored by cron/dockets.php), so the House's are read from its website.
 *
 * LIS's schedule (the API's GetScheduleListAsync) links each House meeting to its agenda on the
 * House's website, in its description ("<a href="https://house.vga.virginia.gov/committees/H24001/
 * agendas/5400">(Agenda)</a>"). The committee in that path is wrong, but the agenda's ID is
 * right, and /agendas/<ID> redirects to the agenda. An agenda lists its bills in tables headed
 * "Bill(s)", each linked to LIS ("https://lis.virginia.gov/bill-details/20261/HB678"). In the 2026
 * session, 291 of the House's 297 meetings had an agenda, at most 16 a day.
 *
 * Each run makes the House's stored dockets for those days match the agendas, except where an
 * agenda can't be read, whose stored docket is kept.
 */
final class HouseDockets
{
    private const string SCHEDULE_API = 'https://lis.virginia.gov/Schedule/api/GetScheduleListAsync';
    public const string AGENDA_URL = 'https://house.vga.virginia.gov/agendas/';

    /** How many days after today's agendas are stored for, as cron/dockets.php does the Senate's. */
    public const int DAYS_AHEAD = 6;

    /** Seconds to wait between requests to the House's website. */
    public const int PAUSE = 1;

    /** What an agenda says when it has no bills. */
    private const string NO_BILLS = 'There Are No Bills On This Agenda';

    /**
     * LIS's schedule of meetings, every one since 2022 (about 2 MB).
     *
     * @return list<array<string,mixed>> The API's Schedules.
     * @throws RuntimeException If the request fails, or the schedule is empty.
     */
    public static function schedule(string $lisKey): array
    {
        $response = self::request(self::SCHEDULE_API, ['Accept: application/json', 'WebAPIKey: ' . $lisKey]);
        $decoded = json_decode($response, true);
        if (!is_array($decoded) || !isset($decoded['Schedules']) || !is_array($decoded['Schedules'])) {
            throw new RuntimeException('LIS’s GetScheduleListAsync returned something other than a schedule');
        }
        if ($decoded['Schedules'] === []) {
            throw new RuntimeException('LIS’s schedule lists no meetings');
        }

        return array_values(array_filter($decoded['Schedules'], is_array(...)));
    }

    /**
     * The current committees, indexed as Meetings::committeeIndex() does.
     *
     * @return array{numbers:array<string,int>,names:array<string,int>}
     */
    public static function committees(PDO $dbh): array
    {
        $stmt = $dbh->query('SELECT c1.id, c1.lis_id, c1.chamber, c1.name, c2.name AS parent
            FROM committees AS c1
            LEFT JOIN committees AS c2
                ON c1.parent_id = c2.id
            WHERE
                c1.date_ended IS NULL AND
                c2.date_ended IS NULL');

        return Meetings::committeeIndex($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The House's agendas in the schedule from $from through $through.
     *
     * @param list<array<string,mixed>> $schedules The API's Schedules.
     * @param array{numbers:array<string,int>,names:array<string,int>} $committees From committees().
     * @return array{agendas: list<array{agenda:int,date:string,committee_id:int}>, unmatched: list<string>}
     *     The agendas, and the owners of any whose committee we don't have.
     */
    public static function agendas(array $schedules, array $committees, string $from, string $through): array
    {
        $agendas = [];
        $unmatched = [];
        foreach ($schedules as $schedule) {
            $number = strtoupper(trim((string) ($schedule['CommitteeNumber'] ?? '')));
            if (!str_starts_with($number, 'H')) {
                continue;
            }
            $found = preg_match(
                '#https?://house\.vga\.virginia\.gov/[^"\'\s<>]*?agendas/(\d+)#i',
                (string) ($schedule['Description'] ?? ''),
                $match
            );
            if ($found !== 1) {
                continue;
            }

            $meeting = Meetings::fromSchedule($schedule, $committees);
            if ($meeting === null || $meeting['date'] < $from || $meeting['date'] > $through) {
                continue;
            }
            if ($meeting['committee_id'] === null) {
                $unmatched[] = trim((string) ($schedule['OwnerName'] ?? $number));
                continue;
            }

            $agendas[(int) $match[1]] = [
                'agenda'       => (int) $match[1],
                'date'         => $meeting['date'],
                'committee_id' => $meeting['committee_id'],
            ];
        }
        ksort($agendas);

        return ['agendas' => array_values($agendas), 'unmatched' => array_values(array_unique($unmatched))];
    }

    /**
     * An agenda page from the House's website.
     *
     * @throws RuntimeException If the request fails.
     */
    public static function fetch(int $agenda): string
    {
        return self::request(self::AGENDA_URL . $agenda, ['Accept: text/html']);
    }

    /**
     * The numbers of the bills on an agenda ("hb678"), in its order.
     *
     * @param string $html         An agenda page from the House's website.
     * @param string $lisSessionId LIS's ID for the session ("261"), which ends the session's code in
     *                             the agenda's links to LIS ("20261"). Bills of other sessions are
     *                             left out.
     * @return list<string>|null Null if the page doesn't look like an agenda, or lists bills
     *     somewhere other than its tables of them, as it would if the website changed.
     */
    public static function bills(string $html, string $lisSessionId): ?array
    {
        if (!str_contains($html, 'Meeting Date &amp; Time') && !str_contains($html, 'Meeting Date & Time')) {
            return null;
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($loaded === false) {
            return null;
        }

        $xpath = new DOMXPath($doc);
        $links = $xpath->query('//table[thead/tr/th[normalize-space(.)="Bill(s)"]]'
            . '/tbody/tr/td[1]//a[contains(@href, "/bill-details/")]');
        $bills = [];
        $listed = 0;
        foreach ($links === false ? [] : $links as $link) {
            $href = $link instanceof \DOMElement ? $link->getAttribute('href') : '';
            if (preg_match('#/bill-details/(\d+)/([A-Za-z]+\d+)/?$#', $href, $match) !== 1) {
                continue;
            }
            $listed++;
            if ($lisSessionId !== '' && !str_ends_with($match[1], $lisSessionId)) {
                continue;
            }
            $bills[strtolower($match[2])] = true;
        }

        // Links to bills, but none in the tables of them: the website has changed.
        if ($listed === 0 && !str_contains($html, self::NO_BILLS) && str_contains($html, '/bill-details/')) {
            return null;
        }

        return array_keys($bills);
    }

    /**
     * Make the House's stored dockets from $from through $through match these agendas.
     *
     * @param list<array{agenda:int,date:string,committee_id:int,bills:?list<string>}> $agendas
     *     From agendas(), each with its bills from bills(), or null if it couldn't be read, so that
     *     its committee's stored docket for that day is kept.
     * @return array{agendas:int, bills:int, kept:int, unknown:list<string>} How many agendas and
     *     bills were stored, how many agendas' stored dockets were kept, and the numbers of the
     *     bills that aren't in the database.
     */
    public static function apply(PDO $dbh, int $sessionId, array $agendas, string $from, string $through): array
    {
        $stmt = $dbh->prepare('SELECT number, id FROM bills WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $billIds = array_map(intval(...), $stmt->fetchAll(PDO::FETCH_KEY_PAIR));

        // The committees and days whose agendas couldn't be read.
        $kept = [];
        foreach ($agendas as $agenda) {
            if ($agenda['bills'] === null) {
                $kept[$agenda['date'] . ' ' . $agenda['committee_id']] = $agenda;
            }
        }

        $rows = [];
        $unknown = [];
        $stored = 0;
        foreach ($agendas as $agenda) {
            $key = $agenda['date'] . ' ' . $agenda['committee_id'];
            if ($agenda['bills'] === null || isset($kept[$key])) {
                continue;
            }
            $stored++;
            foreach ($agenda['bills'] as $number) {
                if (!isset($billIds[$number])) {
                    $unknown[] = strtoupper($number);
                    continue;
                }
                $rows[$key . ' ' . $billIds[$number]] = [$agenda['date'], $agenda['committee_id'], $billIds[$number]];
            }
        }

        $sql = 'DELETE dockets
            FROM dockets
            JOIN committees ON committees.id = dockets.committee_id
            WHERE committees.chamber = "house" AND dockets.date BETWEEN ? AND ?';
        $params = [$from, $through];
        foreach ($kept as $agenda) {
            $sql .= ' AND NOT (dockets.date = ? AND dockets.committee_id = ?)';
            array_push($params, $agenda['date'], $agenda['committee_id']);
        }

        $dbh->beginTransaction();
        try {
            $dbh->prepare($sql)->execute($params);
            $insert = $dbh->prepare('INSERT INTO dockets (date, committee_id, bill_id, date_created)
                VALUES (?, ?, ?, NOW())');
            foreach ($rows as $row) {
                $insert->execute($row);
            }
            $dbh->commit();
        } catch (\Throwable $e) {
            $dbh->rollBack();
            throw $e;
        }

        return [
            'agendas' => $stored,
            'bills'   => count(array_unique(array_column($rows, 2))),
            'kept'    => count($kept),
            'unknown' => array_values(array_unique($unknown)),
        ];
    }

    /**
     * A GET request, following redirects.
     *
     * @param list<string> $headers
     * @throws RuntimeException If it fails, or returns anything but an HTTP 200.
     */
    private static function request(string $url, array $headers): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'Richmond Sunlight (https://www.richmondsunlight.com/)',
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 60,
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            throw new RuntimeException('the request for ' . $url . ' failed with “' . curl_error($ch) . '”');
        }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($status !== 200) {
            throw new RuntimeException($url . ' returned an HTTP ' . $status);
        }

        return (string) $response;
    }
}
