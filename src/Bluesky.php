<?php

declare(strict_types=1);

namespace RsMachine;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Posts to Bluesky, as one account, with an app password (not the account's own password), through
 * the AT Protocol's HTTP API: com.atproto.server.createSession to log in, and
 * com.atproto.repo.createRecord to post. For cron/tasks/day_post.php.
 *
 * A post can have links in its text (facets, which say where each link is in the text, in bytes),
 * and a link below it, as a card (an app.bsky.embed.external embed: the address, a title, and a
 * description).
 */
final class Bluesky
{
    /** The server of accounts that Bluesky hosts. */
    public const string SERVICE = 'https://bsky.social';

    /** The longest post that Bluesky allows, in graphemes. */
    public const int MAX_LENGTH = 300;

    private ?string $accessJwt = null;
    private ?string $did = null;

    /**
     * @param string $handle The account, e.g. "richmondsunlight.com"
     * @param string $appPassword One of its app passwords
     * @param ?Closure(string $url, array<int,string> $headers, string $body): array{status: int, body: string} $http
     *        Makes a POST request, for tests. By default, with curl.
     */
    public function __construct(
        private readonly string $handle,
        private readonly string $appPassword,
        private readonly ?Closure $http = null,
        private readonly string $service = self::SERVICE
    ) {
    }

    /**
     * Log in.
     *
     * @throws RuntimeException If Bluesky refuses, or can't be reached.
     */
    public function login(): void
    {
        $session = $this->call('com.atproto.server.createSession', [
            'identifier' => $this->handle,
            'password'   => $this->appPassword,
        ]);
        if (!isset($session['accessJwt'], $session['did']) || !is_string($session['accessJwt'])) {
            throw new RuntimeException('Bluesky’s login gave no session');
        }
        $this->accessJwt = $session['accessJwt'];
        $this->did = (string) $session['did'];
    }

    /**
     * Post.
     *
     * @param array $record From record()
     * @return array{uri: string, cid: string} The post's URI and CID
     * @throws RuntimeException If it isn't logged in, or Bluesky refuses, or can't be reached.
     */
    public function post(array $record): array
    {
        if ($this->accessJwt === null || $this->did === null) {
            throw new RuntimeException('It must log in to Bluesky before posting');
        }
        $created = $this->call('com.atproto.repo.createRecord', [
            'repo'       => $this->did,
            'collection' => 'app.bsky.feed.post',
            'record'     => $record,
        ], $this->accessJwt);
        if (!isset($created['uri'], $created['cid'])) {
            throw new RuntimeException('Bluesky didn’t say where the post is');
        }

        return ['uri' => (string) $created['uri'], 'cid' => (string) $created['cid']];
    }

    /**
     * A post, as Bluesky stores it.
     *
     * @param string $text At most MAX_LENGTH graphemes
     * @param list<array{start: int, end: int, uri: string}> $links Links in the text, by where they
     *        are in it, in bytes
     * @param ?array{uri: string, title: string, description: string} $card A link below the post
     * @param ?DateTimeImmutable $at When it was written (now, by default)
     * @return array<string, mixed>
     * @throws RuntimeException If the text is too long, or a link isn't within it.
     */
    public static function record(
        string $text,
        array $links = [],
        ?array $card = null,
        ?DateTimeImmutable $at = null
    ): array {
        $length = function_exists('grapheme_strlen') ? grapheme_strlen($text) : false;
        if ((is_int($length) ? $length : mb_strlen($text)) > self::MAX_LENGTH) {
            throw new RuntimeException('The post is longer than Bluesky allows');
        }

        $at = ($at ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
        $record = [
            '$type'     => 'app.bsky.feed.post',
            'text'      => $text,
            'createdAt' => $at->format('Y-m-d\TH:i:s.v\Z'),
            'langs'     => ['en'],
        ];

        $facets = [];
        foreach ($links as $link) {
            if ($link['start'] < 0 || $link['end'] <= $link['start'] || $link['end'] > strlen($text)) {
                throw new RuntimeException('A link isn’t within the post’s text');
            }
            $facets[] = [
                'index'    => ['byteStart' => $link['start'], 'byteEnd' => $link['end']],
                'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => $link['uri']]],
            ];
        }
        if ($facets !== []) {
            $record['facets'] = $facets;
        }

        if ($card !== null) {
            $record['embed'] = [
                '$type'    => 'app.bsky.embed.external',
                'external' => [
                    'uri'         => $card['uri'],
                    'title'       => $card['title'],
                    'description' => $card['description'],
                ],
            ];
        }

        return $record;
    }

    /**
     * Call one of the API's procedures.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     * @throws RuntimeException If Bluesky refuses, or can't be reached.
     */
    private function call(string $procedure, array $body, ?string $token = null): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $response = ($this->http ?? self::curl(...))(
            $this->service . '/xrpc/' . $procedure,
            $headers,
            json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );

        $decoded = json_decode($response['body'], true);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            // Bluesky's errors are like
            // {"error": "AuthenticationRequired", "message": "Invalid identifier or password"}.
            $why = is_array($decoded)
                ? trim(($decoded['error'] ?? '') . ': ' . ($decoded['message'] ?? ''), ': ')
                : '';
            throw new RuntimeException($procedure . ' failed (HTTP ' . $response['status'] . ')'
                . ($why !== '' ? ': ' . $why : ''));
        }
        if (!is_array($decoded)) {
            throw new RuntimeException($procedure . ' gave a response that isn’t JSON');
        }

        return $decoded;
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string}
     * @throws RuntimeException If the request couldn't be made.
     */
    private static function curl(string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            throw new RuntimeException('Bluesky couldn’t be reached: ' . curl_error($ch));
        }

        return ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => (string) $response];
    }
}
