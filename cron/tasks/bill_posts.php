<?php

/**
 * BILL POSTS
 *
 * Three times a day (BillPosts::RUN_TIMES: 12:30, 3:30, and 6:00), posts
 * to Bluesky about the bills that the General Assembly did the most important things with since the
 * last run: up to two a run and three a day, each about one bill's step ("The Senate passed SB 2,
 * @patron’s bill to create paid family and medical leave, 21–19."), with a link to the bill's page,
 * whose card has a picture that says more (how each party voted, how far the bill has come).
 * richmondsunlight.com's includes/class.BillPosts.php scores and chooses them, and writes their
 * text, and class.BillClause.php has OpenAI say what each bill would do; see its docs/bluesky.md.
 *
 * Each run stores every candidate it scored in bluesky_posts (see RsMachine\BlueskyPosts): those
 * posted, and those passed over (status "skipped", with why), so that the score can be tuned
 * against what was passed over, and so that one passed over only because the run had posted enough
 * is considered again by the next run.
 *
 * It runs all year, not only in the legislative season, since the governor acts on bills into May,
 * and special sessions come at any time; when nothing worth a post has happened, it does nothing.
 * It's scheduled at the hours and half hours around the run times, and does nothing at the others.
 * To do a run that was missed (as when the server was down), or to try one against a local
 * database, give its time in BILL_POSTS_RUN, e.g.
 *
 *     BILL_POSTS_RUN='2026-01-26 15:30:00' php cron/run.php bill_posts
 *
 * A run is done only once, and only if no later one has been.
 *
 * BLUESKY_POST (in settings) decides what it does, as for day_post:
 *
 *   off      Nothing.
 *   dry-run  Chooses and writes the posts, logs them, and stores them, but doesn't post them. The
 *            default.
 *   on       Posts them, as BLUESKY_HANDLE, with the app password BLUESKY_APP_PASSWORD, tagging
 *            each bill's patron if they're on Bluesky.
 */

declare(strict_types=1);

use RsMachine\Bluesky;
use RsMachine\BlueskyPosts;
use RsMachine\OpenAiChat;
use RsMachine\OpenAiQuota;
use RsMachine\TaskContext;
use RsMachine\TaskResult;

return function (TaskContext $ctx): TaskResult {

    $mode = defined('BLUESKY_POST') ? (string) BLUESKY_POST : 'dry-run';
    if ($mode === 'off') {
        return TaskResult::skipped('BLUESKY_POST is off');
    }
    if (!in_array($mode, ['dry-run', 'on'], true)) {
        return TaskResult::failed('BLUESKY_POST is "' . $mode . '"; it must be off, dry-run, or on');
    }
    if (!class_exists('BillPosts') || !class_exists('BillClause')) {
        return TaskResult::failed('BillPosts is unavailable; is includes/ up to date?');
    }
    $handle = defined('BLUESKY_HANDLE') ? (string) BLUESKY_HANDLE : '';
    $password = defined('BLUESKY_APP_PASSWORD') ? (string) BLUESKY_APP_PASSWORD : '';
    if ($mode === 'on' && ($handle === '' || $password === '')) {
        return TaskResult::failed('BLUESKY_POST is on, but BLUESKY_HANDLE or BLUESKY_APP_PASSWORD is empty');
    }

    $at = getenv('BILL_POSTS_RUN');
    $run = BillPosts::run_time(is_string($at) && $at !== '' ? $at : date('Y-m-d H:i:s'));
    if ($run === null) {
        return TaskResult::skipped('it isn\'t one of the run times (' . implode(', ', BillPosts::RUN_TIMES) . ')');
    }
    $lastRun = BlueskyPosts::lastBillRun($ctx->dbh);
    if ($lastRun !== null && $lastRun >= $run) {
        return TaskResult::skipped('this run (' . $run . ') has run already');
    }
    $today = substr($run, 0, 10);

    // What's arrived since the last run, and what it passed over only because it had posted enough.
    // BillPosts queries through $GLOBALS['db'], which TaskRunner sets.
    $since = BillPosts::since($lastRun, $run);
    $carried = $since === $lastRun ? BillPosts::carried(BlueskyPosts::skippedInRun($ctx->dbh, $lastRun), $run) : [];
    $chosen = BillPosts::choose(
        array_merge($carried, BillPosts::candidates($since, $run)),
        BlueskyPosts::billPosts($ctx->dbh, $run, $mode === 'dry-run'),
        $today
    );
    if ($chosen === []) {
        return TaskResult::skipped('nothing worth a post has happened since ' . $since);
    }

    // What each bill to be posted would do, written by the model if no earlier post has said; if
    // it can't be asked, a post names the bill by its catch line.
    $quota = OpenAiQuota::shared();
    $exhausted = false;
    $complete = defined('OPENAI_KEY') && OPENAI_KEY !== '' && $quota->pausedUntil() === null
        ? OpenAiChat::completer(OPENAI_KEY, BillClause::MODEL, 'bill_posts', $ctx->log, $quota, $exhausted)
        : fn() => null;
    $posts = BillPosts::describe(
        array_values(array_filter($chosen, fn($candidate) => $candidate['decision'] === 'post')),
        $complete
    );

    foreach ($chosen as $candidate) {
        if ($candidate['decision'] !== 'post') {
            BlueskyPosts::addBill($ctx->dbh, $run, $candidate, BillPosts::text($candidate, $today), null, 'skipped');
        }
    }

    // Fetch a picture, or null.
    $fetch = function (string $url): ?string {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => true]);
        $body = curl_exec($ch);
        $ok = is_string($body) && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200
            && str_starts_with((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE), 'image/');
        return $ok ? $body : null;
    };

    $metrics = ['mode' => $mode, 'candidates' => count($chosen), 'posts' => count($posts), 'failed' => 0];
    $bluesky = null;
    foreach ($posts as $candidate) {
        $text = BillPosts::text($candidate, $today);
        $number = BillPosts::number($candidate['bill']['number']);
        if (($candidate['clause']['clause'] ?? null) === null && ($candidate['clause']['problems'] ?? []) !== []) {
            $ctx->log->put('Bill posts: ' . $number . '’s clause failed its checks, so its post names it by its catch '
                . 'line: ' . implode(' ', $candidate['clause']['problems']), 4);
        }

        if ($mode === 'dry-run') {
            BlueskyPosts::addBill($ctx->dbh, $run, $candidate, $text, BillClause::MODEL, 'dry-run');
            $ctx->log->put('Bill posts (dry run) would post: ' . $text, 3);
            continue;
        }

        $id = BlueskyPosts::addBill($ctx->dbh, $run, $candidate, $text, BillClause::MODEL, 'posting');
        try {
            if ($bluesky === null) {
                $bluesky = new Bluesky($handle, $password);
                $bluesky->login();
            }
            // The patron's tag, if their handle still leads to an account; if it doesn't, the
            // handle is left as plain text.
            $mentions = [];
            foreach (BillPosts::mentions($text, $candidate) as $mention) {
                $did = $bluesky->resolveHandle($mention['handle']);
                if ($did !== null) {
                    $mentions[] = ['start' => $mention['start'], 'end' => $mention['end'], 'did' => $did];
                } else {
                    $ctx->log->put('Bill posts: @' . $mention['handle'] . ' (the patron of ' . $number
                        . ') isn’t on Bluesky any more, so the post doesn’t tag them; check people.bluesky.', 5);
                }
            }
            // The card's picture (see richmondsunlight.com's includes/class.BillPostImage.php),
            // which the website draws from the post just stored. Without it, the card has none.
            $card = BillPosts::card($candidate);
            $picture = $fetch(BillPosts::image_url($id));
            if ($picture !== null) {
                try {
                    $card['thumb'] = $bluesky->uploadBlob($picture, 'image/png');
                } catch (RuntimeException $e) {
                    $ctx->log->put('Bill posts: the picture for ' . $number . ' couldn’t be uploaded: ' . $e->getMessage(), 5);
                }
            } else {
                $ctx->log->put('Bill posts: the picture for ' . $number . ' couldn’t be fetched from '
                    . BillPosts::image_url($id), 5);
            }
            $record = Bluesky::record(
                $text,
                BillPosts::links($text, $candidate),
                $card,
                null,
                $mentions
            );
            $where = $bluesky->post($record);
        } catch (RuntimeException $e) {
            BlueskyPosts::failed($ctx->dbh, $id, $e->getMessage());
            $ctx->log->put('Bill posts: the post about ' . $number . ' couldn’t be posted: ' . $e->getMessage(), 6);
            $metrics['failed']++;
            continue;
        }
        BlueskyPosts::succeeded($ctx->dbh, $id, $where);
        $ctx->log->put('Bill posts: posted ' . (BlueskyPosts::url($where['uri']) ?? $where['uri']), 3);
    }

    return $metrics['failed'] > 0 && $metrics['failed'] === count($posts)
        ? TaskResult::failed('couldn’t post to Bluesky (see the log)')
        : TaskResult::completed($metrics);
};
