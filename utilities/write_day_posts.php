<?php

/*
 * Write the Bluesky posts of the days given, as cron/tasks/day_post.php would, and print them, so
 * that they can be read before any are posted. Nothing is posted or stored.
 *
 * Usage: php utilities/write_day_posts.php YYYY-MM-DD [YYYY-MM-DD ...]
 *   Days outside a session are skipped, as the task skips them. Each day takes one or two requests
 *   to OpenAI (a second if the first post fails its checks).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

$dates = array_slice($argv, 1);
foreach ($dates as $date) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
        $dates = [];
        break;
    }
}
if (count($dates) === 0) {
    fwrite(STDERR, "Usage: php utilities/write_day_posts.php YYYY-MM-DD [YYYY-MM-DD ...]\n");
    exit(1);
}
if (!class_exists('DayPost')) {
    fwrite(STDERR, "includes/class.DayPost.php is missing.\n");
    exit(1);
}
if (!defined('OPENAI_KEY') || empty(OPENAI_KEY)) {
    fwrite(STDERR, "OPENAI_KEY is not configured.\n");
    exit(1);
}

$database = new Database();
$database->connect_mysqli();
$log = new Log();
$exhausted = false;
$complete = \RsMachine\OpenAiChat::completer(
    OPENAI_KEY,
    DayBrief::MODEL,
    'write_day_posts',
    $log,
    \RsMachine\OpenAiQuota::shared(),
    $exhausted
);

$counts = ['model' => 0, 'template' => 0];
foreach ($dates as $date) {
    if ($exhausted) {
        fwrite(STDERR, "OpenAI's spend limit has been reached, so no more posts were written.\n");
        break;
    }
    echo '== ' . $date . "\n";
    $day = Day::record_for_api($date);
    if ($day === null || !$day['in_session']) {
        echo "Skipped: the General Assembly wasn't in session.\n\n";
        continue;
    }
    $input = DayBrief::input($day);
    $written = $input !== null ? DayPost::write($input, $complete) : null;
    if ($written === null) {
        echo "Skipped: there's nothing to post about.\n\n";
        continue;
    }

    $text = DayPost::text($written['text']);
    $counts[$written['source']]++;
    echo $text . "\n";
    echo '[' . DayBrief::length($text) . ' characters; links to ' . DayPost::card($date)['uri'];
    foreach (DayPost::links($text, $day) as $link) {
        echo ', and ' . $link['uri'];
    }
    echo "]\n";
    if ($written['source'] === 'template') {
        echo "Made from the day's summary, since what the model wrote failed its checks:\n"
            . ($written['draft'] !== null ? wordwrap($written['draft'], 100) . "\n" : '')
            . '- ' . implode("\n- ", $written['problems']) . "\n";
    }
    echo "\n";
}

echo $counts['model'] . ' written by the model, ' . $counts['template'] . " made from the day's summary.\n";
