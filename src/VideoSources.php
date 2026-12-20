<?php

declare(strict_types=1);

namespace RsMachine;

use RichmondSunlight\VideoProcessor\Scraper\VideoSourceScraperInterface;

/**
 * Scrapes each source of video, so that one failing doesn't stop the others.
 *
 * In December 2026 the House's site went away, and its 404 ended start_video_processor.php
 * before it looked at the Senate's videos or the work waiting, so nothing was launched.
 */
final class VideoSources
{
    /**
     * A source that fails is left out of the result, not returned empty: its snapshot must be
     * kept, or all its videos would look new once it's back.
     *
     * @param array<string,VideoSourceScraperInterface> $scrapers by source name
     * @param callable(string): void $report told of each failure
     * @return array<string,array<int,array<string,mixed>>> records by source name
     */
    public static function scrape(array $scrapers, callable $report): array
    {
        $records = [];
        foreach ($scrapers as $source => $scraper) {
            try {
                $records[$source] = $scraper->scrape();
            } catch (\Throwable $e) {
                $report(sprintf('Could not scrape %s videos, continuing without them: %s', $source, $e->getMessage()));
            }
        }

        return $records;
    }
}
