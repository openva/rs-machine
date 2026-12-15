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
 * com.atproto.repo.createRecord to post. For cron/tasks/day_post.php and bill_posts.php.
 *
 * A post can have links and mentions in its text (facets, which say where each is in the text, in
 * bytes; a mention names an account by its DID, which resolveHandle() finds from its handle), and a
 * link below it, as a card (an app.bsky.embed.external embed: the address, a title, a description,
 * and a picture, which uploadBlob() uploads first).
 */
final class Bluesky
{
    /** The server of accounts that Bluesky hosts. */
    public const string SERVICE = 'https://bsky.social';

    /** The biggest picture that a card can have, in bytes. */
    public const int MAX_BLOB = 1000000;

    /** Bluesky's public API, which finds accounts' DIDs without logging in. */
    public const string PUBLIC_API = 'https://public.api.bsky.app';

    /** The longest post that Bluesky allows, in graphemes. */
    public const int MAX_LENGTH = 300;

    private ?string $accessJwt = null;
    private ?string $did = null;

    /**
     * @param string $handle The account, e.g. "richmondsunlight.com"
     * @param string $appPassword One of its app passwords
     * @param ?Closure(string $url, array<int,string> $headers, string $body, string $method): array{status: int, body: string} $http
     *        Makes a request (a POST, or a GET, whose body is empty), for tests. By default, with curl.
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
     * Upload a picture, for a card (see record()).
     *
     * @param string $bytes The picture
     * @param string $type Its MIME type
     * @return array<string, mixed> The blob, as record() takes it
     * @throws RuntimeException If it isn't logged in, the picture is too big, or Bluesky refuses, or
     *         can't be reached.
     */
    public function uploadBlob(string $bytes, string $type = 'image/png'): array
    {
        if ($this->accessJwt === null) {
            throw new RuntimeException('It must log in to Bluesky before uploading');
        }
        if (strlen($bytes) > self::MAX_BLOB) {
            throw new RuntimeException('The picture is bigger than Bluesky allows');
        }
        $uploaded = $this->call('com.atproto.repo.uploadBlob', null, $this->accessJwt, null, $bytes, $type);
        if (!isset($uploaded['blob']) || !is_array($uploaded['blob'])) {
            throw new RuntimeException('Bluesky didn’t say what it stored the picture as');
        }

        return $uploaded['blob'];
    }

    /**
     * An account's DID, from its handle ("martymartinez.bsky.social"), for a mention of it.
     *
     * @return ?string Null if there's no such account (its handle has changed, or it's gone), or
     *                 Bluesky can't be reached, so that the post can go out without the mention.
     */
    public function resolveHandle(string $handle): ?string
    {
        try {
            $resolved = $this->call(
                'com.atproto.identity.resolveHandle?handle=' . rawurlencode($handle),
                null,
                null,
                self::PUBLIC_API
            );
        } catch (RuntimeException) {
            return null;
        }
        $did = $resolved['did'] ?? null;

        return is_string($did) && str_starts_with($did, 'did:') ? $did : null;
    }

    /**
     * A post, as Bluesky stores it.
     *
     * @param string $text At most MAX_LENGTH graphemes
     * @param list<array{start: int, end: int, uri: string}> $links Links in the text, by where they
     *        are in it, in bytes
     * @param ?array{uri: string, title: string, description: string, thumb?: array<string, mixed>} $card
     *        A link below the post, and its picture (a blob, from uploadBlob())
     * @param ?DateTimeImmutable $at When it was written (now, by default)
     * @param list<array{start: int, end: int, did: string}> $mentions Accounts named in the text
     *        ("@martymartinez.bsky.social"), by where they are in it, in bytes, and their DIDs
     * @return array<string, mixed>
     * @throws RuntimeException If the text is too long, or a link or mention isn't within it.
     */
    public static function record(
        string $text,
        array $links = [],
        ?array $card = null,
        ?DateTimeImmutable $at = null,
        array $mentions = []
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
        foreach ($mentions as $mention) {
            if ($mention['start'] < 0 || $mention['end'] <= $mention['start'] || $mention['end'] > strlen($text)) {
                throw new RuntimeException('A mention isn’t within the post’s text');
            }
            $facets[] = [
                'index'    => ['byteStart' => $mention['start'], 'byteEnd' => $mention['end']],
                'features' => [['$type' => 'app.bsky.richtext.facet#mention', 'did' => $mention['did']]],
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
            if (isset($card['thumb'])) {
                $record['embed']['external']['thumb'] = $card['thumb'];
            }
        }

        return $record;
    }

    /**
     * Call one of the API's procedures (with a body, by POST: JSON, or else raw bytes, of a type)
     * or queries (without, by GET, with its parameters in $procedure).
     *
     * @param ?array<string, mixed> $body
     * @return array<string, mixed>
     * @throws RuntimeException If Bluesky refuses, or can't be reached.
     */
    private function call(
        string $procedure,
        ?array $body,
        ?string $token = null,
        ?string $service = null,
        ?string $raw = null,
        string $type = 'application/json'
    ): array {
        $headers = ['Accept: application/json'];
        if ($body !== null || $raw !== null) {
            $headers[] = 'Content-Type: ' . $type;
        }
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $response = ($this->http ?? self::curl(...))(
            ($service ?? $this->service) . '/xrpc/' . $procedure,
            $headers,
            $raw ?? ($body !== null
                ? json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : ''),
            $body !== null || $raw !== null ? 'POST' : 'GET'
        );
        $procedure = explode('?', $procedure)[0];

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
    private static function curl(string $url, array $headers, string $body, string $method = 'POST'): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
        ]);
        if ($method === 'POST') {
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]);
        }
        $response = curl_exec($ch);
        if ($response === false) {
            throw new RuntimeException('Bluesky couldn’t be reached: ' . curl_error($ch));
        }

        return ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => (string) $response];
    }
}
