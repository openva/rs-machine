<?php

use PHPUnit\Framework\TestCase;
use RsMachine\ArticleCards;
use RsMachine\NewsFeeds;

require_once __DIR__ . '/../../includes/vendor/autoload.php';

/**
 * ArticleCards, which makes the cards that bill pages show for news articles, and NewsFeeds, which
 * reads the feeds they come from, with stand-ins for the web and for S3.
 */
class ArticleCardsTest extends TestCase
{
    private const string ARTICLE = 'https://news.example.com/2026/12/01/a-bill-advances/';

    /** A WordPress feed's item: its picture is only in its content. */
    private const string WORDPRESS_FEED = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">
        <channel><title>News</title>
        <item>
            <title>A bill advances</title>
            <link>https://news.example.com/2026/12/01/a-bill-advances/</link>
            <pubDate>Tue, 01 Dec 2026 14:00:00 +0000</pubDate>
            <description><![CDATA[<p>The House passed HB 42 on Monday, 51&#8211;49, after a long debate [&#8230;]</p>
            <p>The post <a href="https://news.example.com/">A bill advances</a> appeared first on News.</p>]]></description>
            <content:encoded><![CDATA[<figure><img width="1024" src="https://news.example.com/wp-content/uploads/hb42-1024x683.jpg?a=1&#038;b=2" /></figure><p>The House passed HB 42.</p>]]></content:encoded>
        </item>
        </channel></rss>
        XML;

    /** A Ghost feed's item, whose picture is a media:content. */
    private const string GHOST_FEED = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0" xmlns:media="http://search.yahoo.com/mrss/">
        <channel><title>News</title>
        <item>
            <title>Another bill</title>
            <link>https://ghost.example.com/another-bill/</link>
            <pubDate>Wed, 02 Dec 2026 14:00:00 +0000</pubDate>
            <description>A summary.</description>
            <media:content url="https://ghost.example.com/content/images/bill.png" medium="image"/>
        </item>
        </channel></rss>
        XML;

    public function testReadsAWordPressFeed(): void
    {
        $items = NewsFeeds::items(self::WORDPRESS_FEED);

        $this->assertCount(1, $items);
        $this->assertSame('A bill advances', $items[0]['title']);
        $this->assertSame(self::ARTICLE, $items[0]['link']);
        $this->assertSame('2026-12-01', $items[0]['date']);
        $this->assertNull($items[0]['image']);
        $this->assertStringContainsString('<img', $items[0]['content']);
    }

    public function testReadsAFeedItemsMediaContent(): void
    {
        $this->assertSame('https://ghost.example.com/content/images/bill.png', NewsFeeds::items(self::GHOST_FEED)[0]['image']);
    }

    public function testDoesNotReadAPageThatIsNotAFeed(): void
    {
        $this->assertFalse(NewsFeeds::items('<html><title>Just a moment…</title></html>'));
    }

    public function testTakesAFeedItemsPictureFromItsContentAndCleansItsDescription(): void
    {
        $card = ArticleCards::fromFeedItem(NewsFeeds::items(self::WORDPRESS_FEED)[0]);

        $this->assertSame('https://news.example.com/wp-content/uploads/hb42-1024x683.jpg?a=1&b=2', $card['image']);
        $this->assertSame('The House passed HB 42 on Monday, 51–49, after a long debate…', $card['description']);
    }

    public function testReadsAPagesOpenGraphTags(): void
    {
        $html = '<html><head>
            <meta name="description" content="The meta description." />
            <meta property="og:title" content="A bill advances" />
            <meta property="og:description" content="Lawmakers&#8217; vote was close." />
            <meta property="og:image" content="//cdn.example.com/hb42.jpg?fit=1200%2C800&#038;ssl=1" />
            </head><body></body></html>';

        $this->assertSame([
            'image' => 'https://cdn.example.com/hb42.jpg?fit=1200%2C800&ssl=1',
            'description' => 'Lawmakers’ vote was close.',
        ], ArticleCards::openGraph($html, self::ARTICLE));
    }

    public function testFallsBackOnAPagesMetaDescriptionAndMakesARelativePictureAbsolute(): void
    {
        $html = '<head><meta name="description" content="Just the meta description.">'
            . '<meta name="twitter:image" content="/images/hb42.png"></head>';

        $this->assertSame([
            'image' => 'https://news.example.com/images/hb42.png',
            'description' => 'Just the meta description.',
        ], ArticleCards::openGraph($html, self::ARTICLE));
    }

    public function testFindsNothingOnAPageWithoutTags(): void
    {
        $this->assertSame(
            ['image' => null, 'description' => null],
            ArticleCards::openGraph('<html><title>Just a moment…</title></html>', self::ARTICLE)
        );
    }

    public function testShortensALongDescriptionAtAWord(): void
    {
        $description = ArticleCards::cleanDescription(str_repeat('legislators debated ', 30));

        $this->assertLessThanOrEqual(ArticleCards::DESCRIPTION_LENGTH + 1, mb_strlen($description));
        $this->assertStringEndsWith('debated…', $description);
    }

    public function testDropsAnEntityThatThePublicationCutOff(): void
    {
        // As Cardinal News's og:description does.
        $this->assertSame(
            'Georgia’s constitution provides a remedy that Virginia…',
            ArticleCards::cleanDescription('Georgia&#8217;s constitution provides a remedy that Virginia&amp;#8…')
        );
    }

    public function testDropsWhatTheDatabaseCantHold(): void
    {
        $this->assertSame('Vote today!', ArticleCards::cleanDescription('Vote 🗳️ today!'));
    }

    public function testTreatsAnEmptyDescriptionAsNone(): void
    {
        $this->assertNull(ArticleCards::cleanDescription(" <p> </p> [&#8230;] "));
    }

    public function testCropsAWidePictureToTheCardsShape(): void
    {
        $jpeg = ArticleCards::thumbnail($this->picture(1920, 600));

        $this->assertSame([ArticleCards::WIDTH, ArticleCards::HEIGHT], array_slice(getimagesizefromstring($jpeg), 0, 2));
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($jpeg)[2]);
    }

    public function testCropsATallPictureToTheCardsShape(): void
    {
        $jpeg = ArticleCards::thumbnail($this->picture(388, 434, 'webp'));

        $this->assertSame([ArticleCards::WIDTH, ArticleCards::HEIGHT], array_slice(getimagesizefromstring($jpeg), 0, 2));
    }

    public function testSkipsAPictureTooSmallToBeTheArticles(): void
    {
        $this->assertNull(ArticleCards::thumbnail($this->picture(120, 120)));
    }

    public function testSkipsWhatIsNotAPicture(): void
    {
        $this->assertNull(ArticleCards::thumbnail('<html>Not found</html>'));
    }

    public function testPrefersThePagesPictureAndDescription(): void
    {
        $stored = [];
        $cards = $this->cards([
            'https://news.example.com/og.jpg' => $this->picture(1200, 630),
            'https://news.example.com/feed.jpg' => $this->picture(1024, 683),
        ], $stored);

        $card = $cards->make(
            self::ARTICLE,
            ['image' => 'https://news.example.com/og.jpg', 'description' => 'From the page.'],
            ['image' => 'https://news.example.com/feed.jpg', 'description' => 'From the feed.']
        );

        $key = 'news/' . hash('sha256', self::ARTICLE) . '.jpg';
        $this->assertSame(['image' => 'https://downloads.example.com/' . $key, 'description' => 'From the page.'], $card);
        $this->assertSame([$key], array_keys($stored));
    }

    public function testFallsBackOnTheFeedWhenThePageCantBeRead(): void
    {
        $stored = [];
        $cards = $this->cards([
            self::ARTICLE => '<html><title>Just a moment…</title></html>',
            'https://news.example.com/feed.jpg' => $this->picture(1024, 683),
        ], $stored);

        $card = $cards->make(
            self::ARTICLE,
            $cards->fromPage(self::ARTICLE),
            ['image' => 'https://news.example.com/feed.jpg', 'description' => 'From the feed.']
        );

        $this->assertSame('From the feed.', $card['description']);
        $this->assertNotNull($card['image']);
        $this->assertCount(1, $stored);
    }

    public function testMakesACardWithoutAPictureWhenThereIsNone(): void
    {
        $stored = [];
        $cards = $this->cards(['https://news.example.com/logo.png' => $this->picture(64, 64)], $stored);

        $card = $cards->make(self::ARTICLE, ['image' => 'https://news.example.com/logo.png', 'description' => 'Text only.']);

        $this->assertSame(['image' => null, 'description' => 'Text only.'], $card);
        $this->assertSame([], $stored);
    }

    /**
     * Cards made with a stand-in for the web (these URLs, and nothing else) and for S3.
     *
     * @param array<string, string> $web Each URL's contents
     * @param array<string, string> $stored Filled with what's stored, by name
     */
    private function cards(array $web, array &$stored): ArticleCards
    {
        return new ArticleCards(
            fn(string $url): string|false => $web[$url] ?? false,
            function (string $key, string $jpeg) use (&$stored): string {
                $stored[$key] = $jpeg;
                return 'https://downloads.example.com/' . $key;
            }
        );
    }

    /** A picture of a size, in a format. */
    private function picture(int $width, int $height, string $format = 'png'): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 90, 160));
        ob_start();
        $format === 'webp' ? imagewebp($image) : imagepng($image);
        return ob_get_clean();
    }
}
