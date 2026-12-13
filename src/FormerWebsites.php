<?php

declare(strict_types=1);

namespace RsMachine;

use DateTimeImmutable;
use DateTimeInterface;
use Memcached;
use PDO;
use RuntimeException;

/**
 * Points former legislators' websites (terms.url) at the Wayback Machine's copy of the site from
 * while they served, since the sites themselves are usually gone, or someone else's by now.
 *
 * Each ended term's URL is replaced with the latest capture from before the term ended that is a
 * page (a 200, of HTML) and isn't a parking page or a hosting platform's notice that the site has
 * expired (see DeadWebsites::pageReason()). It's linked by its timestamp, so it never changes.
 * The original URL remains part of it (https://web.archive.org/web/20131226122740/http://www.example.com/).
 *
 * A term whose URL is already a Wayback Machine URL is done, so nothing else records what's been
 * converted. A term with no good capture keeps its URL, which the website doesn't show for a
 * former legislator, and is tried again on later runs. Current terms are never touched: their
 * sites are checked by cron/tasks/check_websites.php instead.
 *
 * Nothing else in rs-machine reads former terms' URLs (archive_websites, check_websites,
 * LegislatorBluesky, and export.php read only current terms').
 */
class FormerWebsites
{
    public const string PREFIX = 'https://web.archive.org/web/';

    /** How many captures, newest first, are considered before giving up on a term. */
    private const int CANDIDATES = 5;

    /**
     * Seconds between requests to the Wayback Machine, which refuses connections for a while from
     * those that ask too often (22 requests in a minute did it in December 2026; its CDX API's
     * limit is said to be 15 a minute).
     */
    private const int PAUSE = 5;

    private const string USER_AGENT = 'Mozilla/5.0 (compatible; RichmondSunlight/1.0; '
        . '+https://www.richmondsunlight.com/)';

    /** When the last request was made, to space them out. */
    private ?float $lastRequest = null;

    public static function isArchived(string $url): bool
    {
        return str_starts_with(trim($url), self::PREFIX);
    }

    /**
     * A capture's address in the Wayback Machine.
     */
    public static function captureUrl(string $timestamp, string $original): string
    {
        // The CDX API gives some addresses with their default ports ("http://example.com:80/").
        $original = (string) preg_replace(
            ['#^(http://[^/:]+):80(?=/|$)#i', '#^(https://[^/:]+):443(?=/|$)#i'],
            '$1',
            $original
        );

        return self::PREFIX . $timestamp . '/' . $original;
    }

    /**
     * The ended terms whose websites haven't been pointed at the Wayback Machine yet, most
     * recently ended first.
     *
     * @return list<array{id: int, person_id: int, url: string, date_ended: string}>
     */
    public static function terms(PDO $dbh, DateTimeInterface $today, ?int $limit = null): array
    {
        $stmt = $dbh->prepare(
            "SELECT id, person_id, url, date_ended
            FROM terms
            WHERE
                date_ended IS NOT NULL AND date_ended <> '0000-00-00' AND date_ended < :today AND
                url IS NOT NULL AND TRIM(url) <> '' AND
                url NOT LIKE :prefix
            ORDER BY date_ended DESC, id DESC"
            . ($limit === null ? '' : ' LIMIT ' . max(0, $limit))
        );
        $stmt->execute([':today' => $today->format('Y-m-d'), ':prefix' => self::PREFIX . '%']);

        return array_map(
            static fn(array $row) => [
                'id' => (int) $row['id'],
                'person_id' => (int) $row['person_id'],
                'url' => trim((string) $row['url']),
                'date_ended' => (string) $row['date_ended'],
            ],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /**
     * Point ended terms' websites at the Wayback Machine. The first time the Wayback Machine
     * doesn't answer, this stops, rather than keep asking while it's refusing us; the terms it
     * didn't get to are tried on the next run.
     *
     * @param bool $apply Whether to change them, or only say what would change.
     * @return array{results: list<array{term_id: int, person_id: int, url: string, capture: ?string}>,
     *               stopped: ?string} Each term looked up, with the capture it was (or would be)
     *         pointed at, or null if there's no good one; and why it stopped early, if it did.
     */
    public function archive(
        PDO $dbh,
        ?Memcached $mc,
        DateTimeInterface $today,
        bool $apply,
        ?int $limit = null,
    ): array {
        $terms = self::terms($dbh, $today, $limit);
        $update = $dbh->prepare(
            // date_modified is left alone, since legislators.php orders its refreshes by it.
            'UPDATE terms SET url = :capture, date_modified = date_modified WHERE id = :id AND url = :url'
        );

        $results = [];
        $stopped = null;
        foreach ($terms as $term) {
            try {
                $capture = $this->goodCapture($term['url'], new DateTimeImmutable($term['date_ended']));
            } catch (RuntimeException $e) {
                $stopped = $e->getMessage();
                break;
            }

            if ($capture !== null && $apply) {
                $update->execute([':capture' => $capture, ':id' => $term['id'], ':url' => $term['url']]);
                // The website caches each legislator's record by person ID.
                $mc?->delete('legislator-' . $term['person_id']);
            }

            $results[] = [
                'term_id' => $term['id'],
                'person_id' => $term['person_id'],
                'url' => $term['url'],
                'capture' => $capture,
            ];
        }

        return ['results' => $results, 'stopped' => $stopped];
    }

    /**
     * The address of the latest good capture of a site from before a date, or null if there's none.
     *
     * @throws RuntimeException If the Wayback Machine didn't answer.
     */
    public function goodCapture(string $url, DateTimeInterface $before): ?string
    {
        $url = trim($url);
        $response = $this->request(self::cdxUrl($url, $before));
        if ($response === null || $response['status'] !== 200) {
            throw new RuntimeException('the Wayback Machine’s CDX API '
                . ($response === null ? 'didn’t answer' : 'answered HTTP ' . $response['status'])
                . ' for ' . $url);
        }

        $candidates = array_slice(array_reverse(self::captures($response['body'])), 0, self::CANDIDATES);
        foreach ($candidates as $capture) {
            $page = $this->request(self::PREFIX . $capture['timestamp'] . 'id_/' . $capture['original']);
            // Refusing us, or failing, isn't the capture's fault.
            if ($page === null || $page['status'] === 429 || $page['status'] >= 500) {
                throw new RuntimeException('the Wayback Machine '
                    . ($page === null ? 'didn’t answer' : 'answered HTTP ' . $page['status'])
                    . ' for a capture of ' . $url);
            }
            if (
                $page['status'] === 200 && trim(strip_tags($page['body'])) !== ''
                && DeadWebsites::pageReason($capture['original'], $page['body']) === null
            ) {
                return self::captureUrl($capture['timestamp'], $capture['original']);
            }
        }

        return null;
    }

    /**
     * The CDX API's query for a site's last 20 distinct captures from before a date that are pages.
     */
    public static function cdxUrl(string $url, DateTimeInterface $before): string
    {
        $parameters = [
            ['url', $url],
            ['to', $before->format('YmdHis')],
            ['output', 'json'],
            ['fl', 'timestamp,original'],
            // Repeated, not numbered (as http_build_query() would), to apply both.
            ['filter', 'statuscode:200'],
            ['filter', 'mimetype:text/html'],
            // Identical captures are one candidate, not several.
            ['collapse', 'digest'],
            ['limit', '-20'],
        ];

        return 'https://web.archive.org/cdx/search/cdx?' . implode('&', array_map(
            static fn(array $pair) => $pair[0] . '=' . rawurlencode($pair[1]),
            $parameters
        ));
    }

    /**
     * The captures in a CDX API response, oldest first.
     *
     * @return list<array{timestamp: string, original: string}>
     */
    public static function captures(string $json): array
    {
        $rows = json_decode($json, true);
        if (!is_array($rows)) {
            return [];
        }

        $captures = [];
        foreach ($rows as $i => $row) {
            // The first row is the field names.
            if ($i === 0 || !is_array($row) || count($row) < 2) {
                continue;
            }
            [$timestamp, $original] = $row;
            if (is_string($timestamp) && preg_match('/^\d{14}$/', $timestamp) && is_string($original)) {
                $captures[] = ['timestamp' => $timestamp, 'original' => $original];
            }
        }

        return $captures;
    }

    /**
     * A request to the Wayback Machine, at least PAUSE seconds after the last.
     *
     * @return ?array{status: int, body: string} Null if there was no response.
     */
    private function request(string $url): ?array
    {
        if ($this->lastRequest !== null) {
            $wait = (int) ceil($this->lastRequest + self::PAUSE - microtime(true));
            if ($wait > 0) {
                $this->pause($wait);
            }
        }
        $response = $this->get($url);
        $this->lastRequest = microtime(true);

        return $response;
    }

    /**
     * @return ?array{status: int, body: string} Null if there was no response.
     */
    protected function get(string $url): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_ENCODING => '',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($body) || $status === 0) {
            return null;
        }

        return ['status' => $status, 'body' => $body];
    }

    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }
}
