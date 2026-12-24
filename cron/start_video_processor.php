#!/usr/bin/env php
<?php

/**
 * Launch a Video Processor
 *
 * Checks whether new House or Senate videos are available by comparing the
 * latest scraped lists against cached copies on disk. If new videos are found,
 * or the processor has pending work, and no processor is running, launches one:
 * a disposable EC2 instance from rs-video-processor's launch template.
 *
 * Scrapers:
 * - House (video.house.virginia.gov, whose videos are on YouTube)
 * - Senate (Granicus)
 * - Senate YouTube (@SenateofVirginia)
 *
 * This script runs on rs-machine (always-on) to trigger the expensive GPU instance
 * only when there's actual work to do.
 *
 * Intended to run via cron regularly during legislative session.
 */

use Aws\Ec2\Ec2Client;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use RichmondSunlight\VideoProcessor\Jobs\PendingWork;
use RichmondSunlight\VideoProcessor\Scraper\House\HouseVideoSiteScraper;
use RichmondSunlight\VideoProcessor\Scraper\Http\GuzzleHttpClient;
use RichmondSunlight\VideoProcessor\Scraper\Http\RateLimitedHttpClient;
use RichmondSunlight\VideoProcessor\Scraper\Senate\SenateScraper;
use RichmondSunlight\VideoProcessor\Scraper\Senate\SenateYouTubeScraper;
use RsMachine\VideoProcessorLauncher;
use RsMachine\VideoProcessorSize;
use RsMachine\VideoSources;

include_once(__DIR__ . '/../includes/settings.inc.php');
include_once(__DIR__ . '/../includes/functions.inc.php');
include_once(__DIR__ . '/../includes/vendor/autoload.php');

define('MACHINE_CACHE_DIR', __DIR__);

// Each run is a disposable instance launched from this template (rs-video-processor's
// terraform/), which deletes itself when the pipeline is done. rs-machine's instance role
// (rs-machine-instance) needs the rs-video-processor-launch policy, which Terraform attaches.
define('VIDEO_PROCESSOR_LAUNCH_TEMPLATE', 'rs-video-processor');

// Instantiate logging
$log = new Log();

if (!class_exists(HouseVideoSiteScraper::class)) {
    $log->put('rs-video-processor classes are not available via Composer autoload.', 6);
    exit(1);
}

/**
 * Load a cached snapshot of scraped records.
 */
function load_scraper_snapshot(string $path): array
{
    if (!file_exists($path)) {
        return [];
    }

    $payload = json_decode((string)file_get_contents($path), true);
    if (!is_array($payload)) {
        return [];
    }

    return $payload['records'] ?? $payload;
}

/**
 * Persist scraped records to a snapshot file.
 *
 * @param array<int, array<string, mixed>> $records
 */
function save_scraper_snapshot(string $path, array $records): void
{
    $directory = dirname($path);
    if (!is_dir($directory)) {
        mkdir($directory, 0775, true);
    }

    $payload = [
        'generated_at' => date(DATE_ATOM),
        'record_count' => count($records),
        'records' => $records,
    ];

    file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * Build a stable key for a scraped record, mirroring rs-video-processor's pipeline.
 */
function record_key(array $record): string
{
    $id = $record['content_id'] ?? $record['clip_id'] ?? $record['video_id'] ?? uniqid();
    $chamber = $record['chamber'] ?? 'unknown';
    return $chamber . '|' . $id;
}

/**
 * Determine whether any new records exist compared to the cached snapshot.
 *
 * @param array<int, array<string, mixed>> $current
 * @param array<int, array<string, mixed>> $cached
 */
function has_new_records(array $current, array $cached): bool
{
    $current_keys = array_map(record_key(...), $current);
    $cached_keys = array_map(record_key(...), $cached);
    $cached_lookup = array_fill_keys($cached_keys, true);
    return array_any($current_keys, fn($key) => !isset($cached_lookup[$key]));
}

// Scrape latest House and Senate listings
$http = new RateLimitedHttpClient(
    new GuzzleHttpClient(new Client([
        'timeout' => 60,
        'connect_timeout' => 10,
        'headers' => [
            'User-Agent' => 'rs-machine video processor trigger (+https://richmondsunlight.com/)',
        ],
    ])),
    1.0,
    3,
    5.0
);

$house_scraper = new HouseVideoSiteScraper($http, logger: $log, maxRecords: 50);
$senate_scraper = new SenateScraper($http, logger: $log, maxRecords: 50);
$senate_youtube_scraper = new SenateYouTubeScraper(
    $http,
    YOUTUBE_API_KEY ?? '',
    logger: $log,
    maxRecords: 50
);

// A source that fails is left out of $scraped, and the rest, and any pending work, go ahead.
$scraped = VideoSources::scrape(
    [
        'house' => $house_scraper,
        'senate' => $senate_scraper,
        'senate-youtube' => $senate_youtube_scraper,
    ],
    static function (string $message) use ($log): void {
        $log->put($message, 5);
    }
);

$cache_root = rtrim(MACHINE_CACHE_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'video-processor';
$snapshot_path = static fn (string $source): string
    => $cache_root . DIRECTORY_SEPARATOR . $source . '-scrape.json';

$has_new_from = ['house' => false, 'senate' => false, 'senate-youtube' => false];
foreach ($scraped as $source => $records) {
    $has_new_from[$source] = has_new_records($records, load_scraper_snapshot($snapshot_path($source)));
}
$has_new = in_array(true, $has_new_from, true);

// Remember what has been seen only once the instance is known to be up. Saving
// earlier meant a failed start lost the trigger: the video was no longer "new".
$save_snapshots = static function () use ($scraped, $snapshot_path): void {
    foreach ($scraped as $source => $records) {
        save_scraper_snapshot($snapshot_path($source), $records);
    }
};

// A backlog is work too. Count what the processor could do right now, using
// the same queue definitions its workers use.
$pending_total = 0;
$pending_counts = [];
$last_activity = null;
try {
    $pdo = (new Database())->connect();
    if ($pdo instanceof PDO && class_exists(PendingWork::class)) {
        // With S3, PendingWork also counts the videos staged in uploads/ by
        // fetch_youtube_uploads.sh, which would otherwise wait for other work to
        // start a processor. The instance role may list uploads/ (rs-video-processor's
        // terraform/rs_machine.tf).
        $s3 = new S3Client([
            'version' => 'latest',
            'region' => getenv('AWS_DEFAULT_REGION') ?: 'us-east-1',
        ]);
        $pending = new PendingWork($pdo, $s3);
        $pending_counts = $pending->counts();
        $pending_total = array_sum($pending_counts);
        $last_activity = $pending->lastActivity();
    }
} catch (Throwable $e) {
    $log->put('Could not count pending video work: ' . $e->getMessage(), 5);
}

// Once a day, say so if work is waiting and nothing has touched it for days.
if ($pending_total > 0 && (int) date('G') === 12) {
    $idle_days = $last_activity === null ? null : (int) floor((time() - $last_activity) / 86400);
    if ($idle_days === null || $idle_days >= 3) {
        $log->put(sprintf(
            'Video pipeline is not making progress: %d item(s) pending, %s.',
            $pending_total,
            $idle_days === null ? 'and no job has ever been recorded' : "no job touched for {$idle_days} days"
        ), 6);
    }
}

if (!$has_new && $pending_total === 0) {
    $save_snapshots();
    $log->put('No new House or Senate videos and no pending video work.', 1);
    exit(0);
}

$log->put(sprintf(
    'Video work found: new house=%s, new senate=%s, new senate-youtube=%s, pending=%d',
    $has_new_from['house'] ? 'yes' : 'no',
    $has_new_from['senate'] ? 'yes' : 'no',
    $has_new_from['senate-youtube'] ? 'yes' : 'no',
    $pending_total
), 3);

// Initialize the EC2 client. Its credentials are the instance role's, from the instance metadata
// service, as for every other AWS call on rs-machine.
try {
    $ec2 = new Ec2Client([
        'region' => 'us-east-1',
        'version' => '2016-11-15',
    ]);
} catch (Exception $e) {
    $log->put('Could not initialize EC2 client: ' . $e->getMessage(), 6);
    exit(1);
}

$wanted = VideoProcessorSize::choose($pending_counts, $has_new);

$launcher = new VideoProcessorLauncher($ec2, VIDEO_PROCESSOR_LAUNCH_TEMPLATE);
try {
    $running = $launcher->running();
} catch (AwsException $e) {
    $log->put('Could not list running video processors: ' . $e->getMessage(), 5);
    exit(1);
}

if ($running !== []) {
    $save_snapshots();
    $log->put('A video processor is already ' . $running[0]['state'] . ' (' . $running[0]['id'] . ').', 2);
    exit(0);
}

try {
    $launch = $launcher->launch($wanted);
} catch (AwsException $e) {
    $log->put('Failed to launch a video processor: ' . $e->getMessage(), 6);
    exit(1);
}

$save_snapshots();
$log->put(sprintf(
    'Launched a video processor: %s, %s, %s.%s',
    $launch['id'],
    $wanted,
    $launch['market'],
    $launch['spotRefusal'] === null ? '' : ' Spot was refused (' . $launch['spotRefusal'] . ').'
), 4);
