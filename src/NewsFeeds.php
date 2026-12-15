<?php

declare(strict_types=1);

namespace RsMachine;

/**
 * The Virginia publications whose articles are linked to bills (by cron/articles.php), and the
 * reading of their RSS feeds.
 */
final class NewsFeeds
{
    /** Each publication's feed, and its name, as bill pages show it. */
    public const array FEEDS = [
        'https://virginiamercury.com/feed/localFeed/' => 'Virginia Mercury',
        'https://cardinalnews.org/feed/' => 'Cardinal News',
        'https://www.vpm.org/index.rss' => 'Virginia Public Media',
        'https://www.virginiascope.com/feed/' => 'Virginia Scope',
        'https://www.roanokerambler.com/rss/' => 'The Roanoke Rambler',
        'https://virginiabusiness.com/feed/' => 'Virginia Business',
        'https://www.richmonder.org/rss/' => 'The Richmonder',
    ];

    private const string CONTENT_NS = 'http://purl.org/rss/1.0/modules/content/';
    private const string MEDIA_NS = 'http://search.yahoo.com/mrss/';

    /**
     * The items in an RSS feed.
     *
     * @param string $xml The feed
     * @return array<int, array{title: string, link: string, date: string, description: string,
     *               content: string, image: ?string}>|false The items, or false if the feed can't be
     *               read. image is the item's picture, if the feed names one (as media:content,
     *               media:thumbnail, or an enclosure), not counting pictures in its content.
     */
    public static function items(string $xml): array|false
    {
        $previous = libxml_use_internal_errors(true);
        $feed = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($feed === false || !isset($feed->channel)) {
            return false;
        }

        $items = [];
        foreach ($feed->channel->item as $item) {
            $media = $item->children(self::MEDIA_NS);
            $image = null;
            foreach ([$media->content, $media->thumbnail] as $element) {
                $url = (string) ($element->attributes()->url ?? '');
                $medium = (string) ($element->attributes()->medium ?? 'image');
                if ($url !== '' && $medium === 'image') {
                    $image = $url;
                    break;
                }
            }
            if ($image === null && isset($item->enclosure)) {
                $type = (string) $item->enclosure->attributes()->type;
                if (str_starts_with($type, 'image/')) {
                    $image = (string) $item->enclosure->attributes()->url;
                }
            }

            $items[] = [
                'title' => (string) $item->title,
                'link' => (string) $item->link,
                'date' => date('Y-m-d', strtotime((string) $item->pubDate) ?: time()),
                'description' => (string) $item->description,
                'content' => (string) $item->children(self::CONTENT_NS)->encoded,
                'image' => $image,
            ];
        }

        return $items;
    }
}
