<?php

declare(strict_types=1);

namespace RsMachine;

use Aws\S3\S3Client;

/**
 * The card that a bill page shows for a news article about it (bills_news.image and description):
 * a picture and a summary, from the tags that the publication gives its articles for exactly
 * this (Open Graph's og:image and og:description), or else from its feed.
 *
 * Some publications' pages can't be read by a program (Virginia Mercury's ask for a browser
 * check), but their feeds can, and their feeds' items start with the article's picture. So a page
 * is tried first, being what the publication chose for links to the article, and then the feed.
 *
 * The picture is copied, cropped to 16:9 at a fixed size, to downloads.richmondsunlight.com, rather
 * than shown from the publication's site: so that a visitor's browser doesn't ask the publication
 * for it, so that it doesn't break when the publication moves its files, and so that every card's
 * picture is the same shape (publications' range from portraits to 1920-pixel-wide panoramas).
 */
final class ArticleCards
{
    /** The pictures' size, in pixels. Bill pages show them at half that. */
    public const int WIDTH = 400;
    public const int HEIGHT = 225;

    /** Smaller pictures than this are taken to be logos or icons, not the article's picture. */
    private const int MIN_WIDTH = 200;
    private const int MIN_HEIGHT = 100;

    /** Bigger pictures than this, in bytes or pixels, are skipped, so as not to run out of memory. */
    private const int MAX_BYTES = 15_000_000;
    private const int MAX_PIXELS = 40_000_000;

    /** The most of a description that's kept, in characters. */
    public const int DESCRIPTION_LENGTH = 300;

    private const string BUCKET = 'downloads.richmondsunlight.com';
    private const string PREFIX = 'news/';

    /** @var callable(string): (string|false) */
    private $fetch;

    /** @var callable(string, string): ?string */
    private $store;

    /**
     * @param callable(string): (string|false) $fetch Gets a URL's contents, or false
     * @param callable(string, string): ?string $store Stores a JPEG (its contents) under a name
     *        (e.g. "news/0123….jpg"), and returns its URL, or null if it couldn't be stored
     */
    public function __construct(callable $fetch, callable $store)
    {
        $this->fetch = $fetch;
        $this->store = $store;
    }

    /**
     * Cards whose pictures are stored in the downloads bucket on S3.
     *
     * @param ?callable(string): void $log Told when a picture can't be stored
     * @param ?callable(string): (string|false) $fetch Gets a URL's contents (get_content(), unless
     *        given)
     */
    public static function withS3(?callable $log = null, ?callable $fetch = null): self
    {
        $client = new S3Client([
            'version' => 'latest',
            'region' => getenv('AWS_DEFAULT_REGION') ?: 'us-east-1',
        ]);

        return new self(
            $fetch ?? fn(string $url): string|false => get_content($url),
            function (string $key, string $jpeg) use ($client, $log): ?string {
                try {
                    $client->putObject([
                        'Bucket' => self::BUCKET,
                        'Key' => $key,
                        'Body' => $jpeg,
                        // No ACL: the bucket's policy makes everything in it public.
                        'ContentType' => 'image/jpeg',
                        // A name is never reused for a different article.
                        'CacheControl' => 'public, max-age=31536000',
                    ]);
                } catch (\Throwable $e) {
                    if ($log !== null) {
                        $log('Could not store ' . $key . ': ' . $e->getMessage());
                    }
                    return null;
                }

                return 'https://' . self::BUCKET . '/' . $key;
            }
        );
    }

    /**
     * What an article's page says about it, for a card.
     *
     * @return array{image: ?string, description: ?string} The URL of its picture (not yet copied),
     *         and its description; either is null if the page can't be read, or doesn't say
     */
    public function fromPage(string $url): array
    {
        $html = ($this->fetch)($url);
        if ($html === false || $html === '') {
            return ['image' => null, 'description' => null];
        }

        return self::openGraph($html, $url);
    }

    /**
     * What a page's Open Graph tags (or, failing those, Twitter's and its meta description) say.
     *
     * @param string $html The page
     * @param string $url Its URL, for pictures named relative to it
     * @return array{image: ?string, description: ?string}
     */
    public static function openGraph(string $html, string $url): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // The XML declaration makes it read as UTF-8, as these pages are, rather than as Latin-1.
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $tags = [];
        foreach ($document->getElementsByTagName('meta') as $meta) {
            $name = strtolower($meta->getAttribute('property') ?: $meta->getAttribute('name'));
            $tags[$name] ??= trim($meta->getAttribute('content'));
        }

        $image = null;
        foreach (['og:image:secure_url', 'og:image', 'og:image:url', 'twitter:image'] as $name) {
            if (($tags[$name] ?? '') !== '') {
                $image = self::absolute($tags[$name], $url);
                break;
            }
        }

        $description = null;
        foreach (['og:description', 'twitter:description', 'description'] as $name) {
            $description = self::cleanDescription($tags[$name] ?? '');
            if ($description !== null) {
                break;
            }
        }

        return ['image' => $image, 'description' => $description];
    }

    /**
     * What an article's feed item says about it, for a card.
     *
     * @param array{link: string, description: string, content: string, image: ?string} $item An
     *        item, as NewsFeeds::items() gives it
     * @return array{image: ?string, description: ?string}
     */
    public static function fromFeedItem(array $item): array
    {
        $image = $item['image'] ?? null;
        if ($image === null && preg_match('/<img\s[^>]*\bsrc=["\']([^"\']+)["\']/i', $item['content'], $match)) {
            $image = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return [
            'image' => $image === null ? null : self::absolute($image, $item['link']),
            'description' => self::cleanDescription($item['description']),
        ];
    }

    /**
     * An article's card, from what's known about it, best first: its picture (copied, and sized
     * to fit the card) and its description.
     *
     * @param string $url The article
     * @param array{image: ?string, description: ?string} ...$sources What fromPage() and
     *        fromFeedItem() found, in the order to prefer them
     * @return array{image: ?string, description: ?string} The URL of the copy of its picture, and
     *         its description; either is null if none could be had
     */
    public function make(string $url, array ...$sources): array
    {
        $description = null;
        foreach ($sources as $source) {
            if (($source['description'] ?? null) !== null) {
                $description = $source['description'];
                break;
            }
        }

        $image = null;
        $tried = [];
        foreach ($sources as $source) {
            $candidate = $source['image'] ?? null;
            if ($candidate === null || isset($tried[$candidate])) {
                continue;
            }
            $tried[$candidate] = true;
            if (!preg_match('#^https?://#i', $candidate)) {
                continue;
            }

            $binary = ($this->fetch)($candidate);
            $jpeg = $binary === false ? null : self::thumbnail($binary);
            if ($jpeg !== null) {
                $image = ($this->store)(self::PREFIX . hash('sha256', $url) . '.jpg', $jpeg);
                break;
            }
        }

        return ['image' => $image, 'description' => $description];
    }

    /**
     * A picture, cropped to 16:9 and sized for a card, as a JPEG.
     *
     * A picture that's wider than 16:9 loses its sides. One that's taller loses more of its bottom
     * than of its top, where people's faces usually are.
     *
     * @param string $binary The picture, in any format that GD reads (JPEG, PNG, GIF, WebP, AVIF)
     * @return ?string The JPEG, or null if it isn't a picture, or is too small to be the article's
     */
    public static function thumbnail(string $binary): ?string
    {
        if (strlen($binary) > self::MAX_BYTES) {
            return null;
        }
        $size = @getimagesizefromstring($binary);
        if ($size === false) {
            return null;
        }
        [$width, $height] = $size;
        if ($width < self::MIN_WIDTH || $height < self::MIN_HEIGHT || $width * $height > self::MAX_PIXELS) {
            return null;
        }

        $source = @imagecreatefromstring($binary);
        if ($source === false) {
            return null;
        }

        $ratio = self::WIDTH / self::HEIGHT;
        if ($width / $height > $ratio) {
            $crop_height = $height;
            $crop_width = (int) round($height * $ratio);
            $x = intdiv($width - $crop_width, 2);
            $y = 0;
        } else {
            $crop_width = $width;
            $crop_height = (int) round($width / $ratio);
            $x = 0;
            $y = intdiv($height - $crop_height, 4);
        }

        $card = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        // White behind any transparent parts, which a JPEG can't have.
        imagefill($card, 0, 0, imagecolorallocate($card, 255, 255, 255));
        imagecopyresampled($card, $source, 0, 0, $x, $y, self::WIDTH, self::HEIGHT, $crop_width, $crop_height);
        imageinterlace($card, true);

        ob_start();
        imagejpeg($card, null, 80);
        return ob_get_clean() ?: null;
    }

    /**
     * A description, as plain text, of no more than DESCRIPTION_LENGTH characters.
     *
     * WordPress's feeds end descriptions with "[…]" and "The post … appeared first on …," which are
     * removed.
     *
     * @return ?string The description, or null if there's nothing to it
     */
    public static function cleanDescription(string $text): ?string
    {
        // Paragraphs and line breaks are spaces, not nothing.
        $text = preg_replace('#<(?:br|/p|/div|/li)\b[^>]*>#i', ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s*The post .+ appeared first on .+$/su', '', $text) ?? $text;
        $text = preg_replace('/\s*\[(?:…|\.\.\.)\]\s*$/u', '…', $text) ?? $text;
        // Publications that shorten their own descriptions can cut one off mid-entity ("Virginia&#8…").
        $text = preg_replace('/&#x?[0-9a-f]*(?=…?\s*$)/iu', '', $text) ?? $text;
        // bills_news is utf8mb3, which can't hold characters outside the Basic Multilingual Plane
        // (emoji), and refuses the whole row if one is there. Emoji's variation selectors and
        // joiners go with them.
        $text = preg_replace('/[\x{10000}-\x{10FFFF}\x{FE0E}\x{FE0F}\x{200D}]/u', '', $text) ?? $text;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '' || $text === '…') {
            return null;
        }

        if (mb_strlen($text) > self::DESCRIPTION_LENGTH) {
            $text = mb_substr($text, 0, self::DESCRIPTION_LENGTH);
            $space = mb_strrpos($text, ' ');
            if ($space !== false && $space > self::DESCRIPTION_LENGTH / 2) {
                $text = mb_substr($text, 0, $space);
            }
            $text = rtrim($text, " \t,;:.-–—") . '…';
        }

        return $text;
    }

    /** A URL, made absolute if it's relative to the page it's on. */
    private static function absolute(string $url, string $page): string
    {
        $url = trim($url);
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        $parts = parse_url($page);
        $scheme = $parts['scheme'] ?? 'https';
        if (str_starts_with($url, '//')) {
            return $scheme . ':' . $url;
        }
        $origin = $scheme . '://' . ($parts['host'] ?? '');
        if (str_starts_with($url, '/')) {
            return $origin . $url;
        }
        $directory = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/') ?: '/';

        return $origin . $directory . $url;
    }
}
