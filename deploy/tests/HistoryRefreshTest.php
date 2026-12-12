<?php

use PHPUnit\Framework\TestCase;
use RsMachine\HistoryRefresh;
use RsMachine\StateFile;

/**
 * Which bills' histories history.php fetches again, though their status hasn't changed.
 */
class HistoryRefreshTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    public function testNeverFetchedBillsComeFirst(): void
    {
        $lastFetched = [101 => self::NOW - 90_000];

        $this->assertSame([102, 101], HistoryRefresh::due($lastFetched, [101, 102], self::NOW));
    }

    public function testOldestFirst(): void
    {
        $lastFetched = [101 => self::NOW - 90_000, 102 => self::NOW - 200_000, 103 => self::NOW - 100_000];

        $this->assertSame([102, 103, 101], HistoryRefresh::due($lastFetched, [101, 102, 103], self::NOW));
    }

    public function testRecentlyFetchedBillsAreLeftAlone(): void
    {
        $lastFetched = [101 => self::NOW - 3_600, 102 => self::NOW - HistoryRefresh::MAX_AGE];

        $this->assertSame([102], HistoryRefresh::due($lastFetched, [101, 102], self::NOW));
    }

    public function testNoMoreThanTheLimit(): void
    {
        $this->assertSame([1, 2], HistoryRefresh::due([], [1, 2, 3], self::NOW, 2));
    }

    /**
     * A bill not among the candidates (one fetched because its status changed, say) isn't
     * fetched twice.
     */
    public function testOnlyCandidates(): void
    {
        $this->assertSame([2], HistoryRefresh::due([], [2], self::NOW));
    }

    /**
     * A bill on today's docket fetched more than about 20 minutes ago is due; one fetched on the
     * previous run, 10 minutes ago, isn't.
     */
    public function testTodaysBillsAreRefetchedEveryOtherRun(): void
    {
        $lastFetched = [101 => self::NOW - 600, 102 => self::NOW - 1_200, 103 => self::NOW - 3_600];

        $this->assertSame([103, 102], HistoryRefresh::dueToday($lastFetched, [101, 102, 103], self::NOW));
    }

    /**
     * Runs start some seconds apart from one 10-minute mark to the next, so a bill fetched a few
     * seconds later in its run than the next run's start is due all the same.
     */
    public function testTodaysBillsAreDueDespiteRunsStartingLate(): void
    {
        $lastFetched = [101 => self::NOW - 1_195];

        $this->assertSame([101], HistoryRefresh::dueToday($lastFetched, [101], self::NOW));
    }

    public function testTodaysBillsNeverFetchedComeFirst(): void
    {
        $this->assertSame(
            [102, 101],
            HistoryRefresh::dueToday([101 => self::NOW - 5_000], [101, 102], self::NOW)
        );
    }

    public function testNoMoreOfTodaysBillsThanTheLimit(): void
    {
        $this->assertCount(
            HistoryRefresh::TODAY_PER_RUN,
            HistoryRefresh::dueToday([], range(1, HistoryRefresh::TODAY_PER_RUN + 10), self::NOW)
        );
    }

    /**
     * A bill on today's floor calendar fetched more than about 30 minutes ago is due; one fetched
     * on either of the previous two runs isn't.
     */
    public function testTodaysFloorBillsAreRefetchedEveryThirdRun(): void
    {
        $lastFetched = [101 => self::NOW - 600, 102 => self::NOW - 1_200, 103 => self::NOW - 1_795];

        $this->assertSame([103], HistoryRefresh::dueOnTheFloor($lastFetched, [101, 102, 103], self::NOW));
    }

    public function testNoMoreOfTodaysFloorBillsThanTheLimit(): void
    {
        $this->assertCount(
            HistoryRefresh::FLOOR_PER_RUN,
            HistoryRefresh::dueOnTheFloor([], range(1, HistoryRefresh::FLOOR_PER_RUN + 10), self::NOW)
        );
    }

    public function testSavesAndLoadsOnlyTheBillsKept(): void
    {
        $path = sys_get_temp_dir() . '/rs-history-fetched-' . bin2hex(random_bytes(4)) . '.json';

        try {
            $this->assertTrue(StateFile::save($path, [7 => 100, 8 => 200, 9 => 300], [8, 9]));
            $this->assertSame([8 => 200, 9 => 300], StateFile::load($path));
        } finally {
            @unlink($path);
        }
    }

    public function testAMissingOrDamagedFileMeansNothingWasFetched(): void
    {
        $path = sys_get_temp_dir() . '/rs-history-fetched-' . bin2hex(random_bytes(4)) . '.json';
        $this->assertSame([], StateFile::load($path));

        file_put_contents($path, '{"8": 2');
        try {
            $this->assertSame([], StateFile::load($path));
        } finally {
            unlink($path);
        }
    }
}
