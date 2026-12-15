<?php

/*
 * Give the news articles already in bills_news their cards (a picture and a description; see
 * RsMachine\ArticleCards). cron/articles.php gives new articles theirs, as it finds them.
 *
 * Each article without a picture is tried: its page first, and then, if that has no picture,
 * its publication's feed, paged back (WordPress's ?paged=2, …) to the article's date. Virginia
 * Mercury's pages can't be read by a program, but its feed can, back to January in about ten
 * pages. Requests are a second apart. It's safe to rerun: articles that have a picture are skipped,
 * and a description is never replaced with nothing.
 *
 * Usage: php utilities/article_cards.php [--apply] [--limit=N]
 *
 * Without --apply, it lists what it finds, and stores nothing.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

use RsMachine\ArticleCards;
use RsMachine\NewsFeeds;

/** The most pages of a feed to read back through. */
const MAX_FEED_PAGES = 20;

$arguments = array_slice($argv, 1);
$apply = in_array('--apply', $arguments, true);
$limit = null;
foreach ($arguments as $argument) {
    if (preg_match('/^--limit=(\d+)$/', $argument, $matches)) {
        $limit = (int) $matches[1];
    }
}

$dbh = new Database()->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}

$fetch = function (string $url): string|false {
    sleep(1);
    return get_content($url, 20);
};
if ($apply) {
    $cards = ArticleCards::withS3(fn(string $message) => fwrite(STDERR, $message . "\n"), $fetch);
} else {
    $cards = new ArticleCards($fetch, fn(string $key): string => '(would store ' . $key . ')');
}

$articles = $dbh->query('SELECT url, publication, MIN(date) AS date
    FROM bills_news
    WHERE image IS NULL
    GROUP BY url, publication
    ORDER BY MIN(date) DESC')->fetchAll(PDO::FETCH_ASSOC);
if ($limit !== null) {
    $articles = array_slice($articles, 0, $limit);
}
echo count($articles) . " articles without pictures.\n";

/*
 * Each publication's feed items, by link, read back as far as the earliest article of it here
 * (only when one of its articles' pages has no picture).
 */
$earliest = [];
foreach ($articles as $article) {
    $earliest[$article['publication']] = $article['date'];
}
$feed_urls = array_flip(NewsFeeds::FEEDS);
$feed_items = [];
$feed_item = function (string $publication, string $url) use (&$feed_items, $feed_urls, $earliest, $fetch): ?array {
    if (!isset($feed_items[$publication])) {
        $feed_items[$publication] = [];
        $feed = $feed_urls[$publication] ?? null;
        for ($page = 1; $feed !== null && $page <= MAX_FEED_PAGES; $page++) {
            $xml = $fetch($page === 1 ? $feed : $feed . (str_contains($feed, '?') ? '&' : '?') . 'paged=' . $page);
            $items = $xml === false ? false : NewsFeeds::items($xml);
            $new = 0;
            foreach ($items ?: [] as $item) {
                if (!isset($feed_items[$publication][$item['link']])) {
                    $feed_items[$publication][$item['link']] = $item;
                    $new++;
                }
            }
            // A feed that doesn't page gives the same items again.
            if ($new === 0 || min(array_column($items, 'date')) < $earliest[$publication]) {
                break;
            }
        }
        echo '(' . count($feed_items[$publication]) . ' items in ' . $publication . "'s feed)\n";
    }

    return $feed_items[$publication][$url] ?? null;
};

$update = $dbh->prepare('UPDATE bills_news
    SET image = :image, description = COALESCE(description, :description)
    WHERE url = :url');
$pictures = 0;
foreach ($articles as $article) {
    $sources = [$cards->fromPage($article['url'])];
    if ($sources[0]['image'] === null) {
        $item = $feed_item($article['publication'], $article['url']);
        if ($item !== null) {
            $sources[] = ArticleCards::fromFeedItem($item);
        }
    }
    $card = $cards->make($article['url'], ...$sources);
    if ($card['image'] !== null) {
        $pictures++;
    }

    echo $article['date'] . ' ' . $article['url'] . "\n    "
        . ($card['image'] ?? 'no picture') . "\n    "
        . mb_substr($card['description'] ?? 'no description', 0, 100) . "\n";

    if ($apply && ($card['image'] !== null || $card['description'] !== null)) {
        $update->execute([
            ':image' => $card['image'],
            ':description' => $card['description'],
            ':url' => $article['url'],
        ]);
    }
}

echo $pictures . ' of ' . count($articles) . ' articles ' . ($apply ? 'got' : 'would get') . " pictures.\n";
