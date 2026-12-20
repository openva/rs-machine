<?php

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Scraper\VideoSourceScraperInterface;
use RsMachine\VideoSources;

require_once __DIR__ . '/../../includes/vendor/autoload.php';

/**
 * RsMachine\VideoSources, which scrapes each source of video so that one failing doesn't stop
 * the others, or the launch of a video processor for work that's waiting.
 */
class VideoSourcesTest extends TestCase
{
    /** @var list<string> */
    private array $reports = [];

    /**
     * @param list<array<string,mixed>>|Throwable $outcome
     */
    private function source(array|Throwable $outcome): VideoSourceScraperInterface
    {
        return new readonly class ($outcome) implements VideoSourceScraperInterface {
            public function __construct(private array|Throwable $outcome)
            {
            }

            public function scrape(): array
            {
                if ($this->outcome instanceof Throwable) {
                    throw $this->outcome;
                }
                return $this->outcome;
            }
        };
    }

    /**
     * @param array<string,VideoSourceScraperInterface> $sources
     * @return array<string,list<array<string,mixed>>>
     */
    private function scrape(array $sources): array
    {
        return VideoSources::scrape($sources, function (string $message): void {
            $this->reports[] = $message;
        });
    }

    public function testEachSourcesRecordsAreReturnedUnderItsName(): void
    {
        $records = $this->scrape([
            'house' => $this->source([['content_id' => 1]]),
            'senate' => $this->source([]),
        ]);

        $this->assertSame(['house' => [['content_id' => 1]], 'senate' => []], $records);
        $this->assertSame([], $this->reports);
    }

    /**
     * A failed source is left out, rather than returned empty, so that its snapshot isn't
     * replaced with an empty one, which would make all its videos look new once it's back.
     */
    public function testASourceThatFailsIsReportedAndLeftOut(): void
    {
        $records = $this->scrape([
            'house' => $this->source(new RuntimeException('404 Not Found')),
            'senate' => $this->source([['clip_id' => 2]]),
        ]);

        $this->assertSame(['senate' => [['clip_id' => 2]]], $records);
        $this->assertCount(1, $this->reports);
        $this->assertStringContainsString('house', $this->reports[0]);
        $this->assertStringContainsString('404 Not Found', $this->reports[0]);
    }

    public function testAnErrorIsContainedToo(): void
    {
        $records = $this->scrape([
            'house' => $this->source(new TypeError('null given')),
            'senate' => $this->source([['clip_id' => 2]]),
        ]);

        $this->assertSame(['senate' => [['clip_id' => 2]]], $records);
    }
}
