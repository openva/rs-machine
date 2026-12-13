<?php

declare(strict_types=1);

namespace RsMachine;

use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

/**
 * Finds current legislators' websites (terms.url) that are gone for good, for
 * cron/tasks/check_websites.php, without keeping any record of past checks.
 *
 * A site that's merely down (a timeout, a 500, a bad certificate) looks just like one that's
 * gone, so failing to load is never counted. Only signs that can't be temporary are:
 *
 *   - its domain isn't registered, according to RDAP;
 *   - its domain has expired, or is on hold or being deleted, according to RDAP;
 *   - its host no longer exists, though its domain's nameservers answer (www.example.com, when
 *     example.com is still registered);
 *   - it's a parking page, or a page saying the domain is for sale, or a hosting platform's page
 *     saying the site has expired or been removed.
 *
 * Anything that can't be determined (the domain's TLD has no RDAP server, or it doesn't respond)
 * counts as alive. So this misses some dead sites, but shouldn't report live ones.
 */
class DeadWebsites
{
    /** Hosts that serve only parked domains and domains for sale (and their subdomains). */
    public const array PARKING_HOSTS = [
        'above.com',
        'afternic.com',
        'atom.com',
        'bodis.com',
        'dan.com',
        'domainmarket.com',
        'hugedomains.com',
        'parkingcrew.net',
        'sedo.com',
        'sedoparking.com',
        'undeveloped.com',
        'uniregistry.com',
    ];

    /**
     * Phrases (lowercase) found only on parking pages, domain sales pages, and hosting platforms'
     * pages for sites that are gone, never on a legislator's own site.
     */
    public const array GONE_PHRASES = [
        // Parking and sales pages.
        'this domain is for sale',
        'this domain may be for sale',
        'the domain name is for sale',
        'buy this domain',
        'this domain is parked',
        'parked free, courtesy of godaddy',
        'this domain has expired',
        'this domain name has expired',
        // Wix.
        'this domain isn’t connected to a website yet',
        'this domain isn\'t connected to a website yet',
        // Squarespace.
        'website expired',
        'this domain is not connected to a website',
        // WordPress.com.
        'is no longer available. this site has been archived or suspended',
        // NationBuilder.
        'this site has been deactivated',
    ];

    /** RDAP statuses (lowercase) of a domain that's lapsed. */
    public const array LAPSED_STATUSES = [
        'client hold',
        'server hold',
        'redemption period',
        'pending delete',
    ];

    /** How much of a page is read. */
    private const int MAX_BYTES = 500_000;

    private const string USER_AGENT = 'Mozilla/5.0 (compatible; RichmondSunlight/1.0; '
        . '+https://www.richmondsunlight.com/)';

    /** RDAP results by domain, so that sites on one domain share a request. */
    private array $rdap = [];

    /** @var ?array<string, string> Each TLD's RDAP server, once they've been fetched. */
    private ?array $servers = null;

    /**
     * Why a website is gone, or null if it isn't (or can't be shown to be).
     */
    public function check(string $url): ?string
    {
        $host = self::host($url);
        if ($host === null) {
            return null;
        }
        $domain = self::registrableDomain($host);

        $this->rdap[$domain] ??= $this->rdapRequest($domain);
        $reason = self::rdapReason($domain, $this->rdap[$domain], new DateTimeImmutable());
        if ($reason !== null) {
            return $reason;
        }

        $page = $this->fetchPage($url);
        if ($page === null) {
            // A host that's gone, under a domain that isn't, is gone. (Ask twice, a few seconds
            // apart, in case the first answer was a passing failure.)
            if ($host !== $domain && $this->hasNameservers($domain) && !$this->hasAddress($host)) {
                $this->pause(5);
                if (!$this->hasAddress($host)) {
                    return $host . ' no longer exists, though ' . $domain . ' does';
                }
            }
            return null;
        }

        return self::pageReason($page['url'], $page['body']);
    }

    /**
     * A URL's host, lowercase, without a trailing dot, adding the scheme if it lacks one.
     */
    public static function host(string $url): ?string
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return rtrim(strtolower($host), '.');
    }

    /**
     * The domain a host is registered under: its last two labels ("www.example.com" →
     * "example.com"). That's wrong for domains under a second-level suffix ("example.co.uk",
     * "ci.richmond.va.us"), whose RDAP lookups then find the suffix registered, so they can't be
     * reported as gone, rather than being reported wrongly.
     */
    public static function registrableDomain(string $host): string
    {
        $labels = explode('.', $host);

        return implode('.', array_slice($labels, -2));
    }

    /**
     * Why RDAP's answer shows a domain is gone, or null if it doesn't.
     *
     * @param ?array{status: int, body: string} $response Null if there was none.
     */
    public static function rdapReason(string $domain, ?array $response, DateTimeInterface $now): ?string
    {
        if ($response === null) {
            return null;
        }

        // The registry's own server, saying it has no such domain.
        if ($response['status'] === 404) {
            return $domain . ' isn’t registered';
        }
        if ($response['status'] !== 200) {
            return null;
        }

        $rdap = self::record($response);
        if ($rdap === null) {
            return null;
        }

        $statuses = array_map(
            static fn($status) => strtolower((string) $status),
            is_array($rdap['status'] ?? null) ? $rdap['status'] : []
        );
        $lapsed = array_values(array_intersect($statuses, self::LAPSED_STATUSES));
        if ($lapsed !== []) {
            return $domain . ' has lapsed (' . implode(', ', $lapsed) . ')';
        }

        $expiration = self::event($rdap, 'expiration');
        if ($expiration !== null && $expiration < $now) {
            return $domain . ' expired on ' . $expiration->format('Y-m-d');
        }

        return null;
    }

    /**
     * Each TLD's RDAP server, from IANA's bootstrap file (https://data.iana.org/rdap/dns.json).
     *
     * @return array<string, string> TLD => base URL, ending in a slash
     */
    public static function bootstrapServers(string $json): array
    {
        $bootstrap = json_decode($json, true);
        $servers = [];
        foreach (is_array($bootstrap['services'] ?? null) ? $bootstrap['services'] : [] as $service) {
            if (!is_array($service) || !is_array($service[0] ?? null) || !is_array($service[1] ?? null)) {
                continue;
            }
            $https = array_values(array_filter(
                $service[1],
                static fn($url) => is_string($url) && str_starts_with($url, 'https://')
            ));
            if ($https === []) {
                continue;
            }
            foreach ($service[0] as $tld) {
                $servers[strtolower((string) $tld)] = rtrim($https[0], '/') . '/';
            }
        }

        return $servers;
    }

    /**
     * An RDAP response's record, if it's a 200 with one.
     *
     * @param ?array{status: int, body: string} $response
     */
    private static function record(?array $response): ?array
    {
        if ($response === null || $response['status'] !== 200) {
            return null;
        }
        $rdap = json_decode($response['body'], true);

        return is_array($rdap) ? $rdap : null;
    }

    /**
     * The date of an RDAP record's event ("registration", "expiration").
     */
    private static function event(array $rdap, string $action): ?DateTimeImmutable
    {
        foreach (is_array($rdap['events'] ?? null) ? $rdap['events'] : [] as $event) {
            if (
                is_array($event) && isset($event['eventAction'], $event['eventDate'])
                && strtolower((string) $event['eventAction']) === $action
            ) {
                try {
                    return new DateTimeImmutable((string) $event['eventDate']);
                } catch (Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Why a page that loaded shows its site is gone, or null if it doesn't.
     *
     * @param string $url  Where the page ended up, after redirects.
     */
    public static function pageReason(string $url, string $body): ?string
    {
        $host = self::host($url);
        if ($host !== null) {
            foreach (self::PARKING_HOSTS as $parking) {
                if ($host === $parking || str_ends_with($host, '.' . $parking)) {
                    return 'it redirects to ' . $parking . ', a domain parking or sales site';
                }
            }
        }

        $text = strip_tags($body);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strtolower((string) preg_replace('/\s+/u', ' ', $text));
        foreach (self::GONE_PHRASES as $phrase) {
            if (str_contains($text, $phrase)) {
                return 'its page says “' . $phrase . '”';
            }
        }

        return null;
    }

    /**
     * A domain's RDAP record, from its registry's server. (Not from rdap.org, which redirects
     * there, but took up to 18 seconds to do so in December 2026.)
     *
     * @return ?array{status: int, body: string} Null if there was no response, or the domain's TLD
     *                                          has no RDAP server.
     */
    protected function rdapRequest(string $domain): ?array
    {
        if ($this->servers === null) {
            $bootstrap = $this->get('https://data.iana.org/rdap/dns.json');
            $this->servers = $bootstrap !== null && $bootstrap['status'] === 200
                ? self::bootstrapServers($bootstrap['body'])
                : [];
        }

        $labels = explode('.', $domain);
        $server = $this->servers[end($labels)] ?? null;
        if ($server === null) {
            return null;
        }

        return $this->get($server . 'domain/' . rawurlencode($domain), ['Accept: application/rdap+json']);
    }

    /**
     * @param list<string> $headers
     * @return ?array{status: int, body: string} Null if there was no response.
     */
    private function get(string $url, array $headers = []): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($body) || $status === 0) {
            return null;
        }

        return ['status' => $status, 'body' => $body];
    }

    /**
     * A page, after redirects, whatever its status, up to MAX_BYTES.
     *
     * @return ?array{url: string, body: string} Null if it couldn't be fetched.
     */
    protected function fetchPage(string $url): ?array
    {
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }

        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            // A slow site isn't gone, so there's no need to wait long for one.
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                $body .= $chunk;
                // Returning less than was given stops the transfer, once there's enough.
                return strlen($body) > self::MAX_BYTES ? 0 : strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $final = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if ($status === 0) {
            return null;
        }

        return ['url' => $final, 'body' => $body];
    }

    protected function hasAddress(string $host): bool
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA | DNS_CNAME);

        return is_array($records) && $records !== [];
    }

    protected function hasNameservers(string $domain): bool
    {
        $records = @dns_get_record($domain, DNS_NS);

        return is_array($records) && $records !== [];
    }

    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }
}
