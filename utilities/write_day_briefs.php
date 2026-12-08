<?php

/*
 * Write the briefs of the days given, which cron/day_briefs.php doesn't do: it only writes the past
 * three days'. Each brief is printed, with any problems its checks found, so that they can be
 * read before anyone sees them. With --save, each is stored, as the cron task would store it:
 * shown on the day's page if it passed its checks, and kept but never shown if it didn't.
 *
 * Usage: php utilities/write_day_briefs.php [--save] YYYY-MM-DD [YYYY-MM-DD ...]
 *   Days outside a session are skipped, as the cron task skips them. Each day takes one or two
 *   requests to OpenAI (a second if the first brief fails its checks).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

$args = array_slice($argv, 1);
$save = in_array('--save', $args, true);
$dates = array_values(array_filter($args, fn($arg) => $arg !== '--save'));
foreach ($dates as $date) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
        $dates = [];
        break;
    }
}
if (count($dates) === 0) {
    fwrite(STDERR, "Usage: php utilities/write_day_briefs.php [--save] YYYY-MM-DD [YYYY-MM-DD ...]\n");
    exit(1);
}

if (!class_exists('DayBrief')) {
    fwrite(STDERR, "includes/class.DayBrief.php is missing.\n");
    exit(1);
}
if (!defined('OPENAI_KEY') || empty(OPENAI_KEY)) {
    fwrite(STDERR, "OPENAI_KEY is not configured.\n");
    exit(1);
}

$database = new Database();
$database->connect_mysqli();
$log = new Log();
$quota = \RsMachine\OpenAiQuota::shared();

$ch = curl_init('https://api.openai.com/v1/chat/completions');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 120);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'Authorization: Bearer ' . OPENAI_KEY,
]);

// Asked as cron/day_briefs.php asks, so that these briefs are what it would write.
$exhausted = false;
$complete = function (array $messages) use ($ch, $log, $quota, &$exhausted): ?string {
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'model' => DayBrief::MODEL,
        'messages' => $messages,
        'reasoning_effort' => 'low',
        'max_completion_tokens' => 3000,
    ]));
    $response = curl_exec($ch);
    if ($response === false) {
        fwrite(STDERR, 'The OpenAI request failed: ' . curl_error($ch) . "\n");
        return null;
    }
    $decoded = json_decode($response, true);
    if (\RsMachine\OpenAiQuota::isExhausted($decoded)) {
        $quota->recordExhausted($log, 'write_day_briefs', $decoded);
        $exhausted = true;
        return null;
    }
    $content = $decoded['choices'][0]['message']['content'] ?? null;
    if (empty($content)) {
        fwrite(STDERR, 'OpenAI returned no brief: '
            . ($decoded['error']['message'] ?? ($decoded['choices'][0]['finish_reason'] ?? 'no reason given')) . "\n");
        return null;
    }
    $quota->clear();
    return $content;
};

$passed = 0;
$failed = 0;
foreach ($dates as $date) {
    if ($exhausted) {
        fwrite(STDERR, "OpenAI's spend limit has been reached, so no more briefs were written.\n");
        break;
    }
    echo "== " . $date . "\n";
    $day = Day::record_for_api($date);
    if ($day === null || !$day['in_session']) {
        echo "Skipped: the General Assembly wasn't in session.\n\n";
        continue;
    }
    $input = DayBrief::input($day);
    if ($input === null) {
        echo "Skipped: there's nothing to write about.\n\n";
        continue;
    }

    $brief = DayBrief::write($input, $complete);
    if ($brief['text'] === null) {
        echo "Nothing was written.\n\n";
        continue;
    }
    echo wordwrap($brief['text'], 100) . "\n";
    if (count($brief['problems']) === 0) {
        $passed++;
        echo "Passed its checks.\n";
    } else {
        $failed++;
        echo "Failed its checks:\n- " . implode("\n- ", $brief['problems']) . "\n";
    }
    if ($save) {
        DayBrief::save($date, $brief, DayBrief::hash($input));
        echo count($brief['problems']) === 0 ? "Saved, and shown on the day's page.\n" : "Saved, but not shown.\n";
    }
    echo "\n";
}

echo $passed . ' passed, ' . $failed . " failed" . ($save ? '' : " (not saved; add --save to store them)") . ".\n";
