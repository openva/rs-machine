<?php

/**
 * DAY POST
 *
 * Each evening that the General Assembly did anything, posts to Bluesky a sentence or two about
 * what it did that day, with a link to its page (/day/YYYY-MM-DD/), for more. OpenAI writes it,
 * from what the day's brief is written from, and it's checked against the day's record; if it fails
 * its checks twice, or OpenAI can't be asked, it's made from the day's summary instead. See
 * richmondsunlight.com's includes/class.DayPost.php and docs/bluesky.md.
 *
 * Each post is recorded in bluesky_posts (see RsMachine\BlueskyPosts), and a day is posted only once.
 *
 * BLUESKY_POST (in settings) decides what it does:
 *
 *   off      Nothing.
 *   dry-run  Writes the post, logs it, and records it in bluesky_posts, but doesn't post it. The
 *            default.
 *   on       Posts it, as BLUESKY_HANDLE, with the app password BLUESKY_APP_PASSWORD.
 */

declare(strict_types=1);

use RsMachine\Bluesky;
use RsMachine\BlueskyPosts;
use RsMachine\OpenAiChat;
use RsMachine\OpenAiQuota;
use RsMachine\TaskContext;
use RsMachine\TaskResult;

return function (TaskContext $ctx): TaskResult {

    if (!defined('LEGISLATIVE_SEASON') || LEGISLATIVE_SEASON !== true) {
        return TaskResult::skipped('it isn\'t the legislative season');
    }

    $mode = defined('BLUESKY_POST') ? (string) BLUESKY_POST : 'dry-run';
    if ($mode === 'off') {
        return TaskResult::skipped('BLUESKY_POST is off');
    }
    if (!in_array($mode, ['dry-run', 'on'], true)) {
        return TaskResult::failed('BLUESKY_POST is "' . $mode . '"; it must be off, dry-run, or on');
    }
    if (!class_exists('DayPost')) {
        return TaskResult::failed('DayPost is unavailable; is includes/ up to date?');
    }
    $handle = defined('BLUESKY_HANDLE') ? (string) BLUESKY_HANDLE : '';
    $password = defined('BLUESKY_APP_PASSWORD') ? (string) BLUESKY_APP_PASSWORD : '';
    if ($mode === 'on' && ($handle === '' || $password === '')) {
        return TaskResult::failed('BLUESKY_POST is on, but BLUESKY_HANDLE or BLUESKY_APP_PASSWORD is empty');
    }

    $date = date('Y-m-d');
    if (BlueskyPosts::posted($ctx->dbh, $date)) {
        return TaskResult::skipped('today has been posted already (or was being posted: see bluesky_posts)');
    }

    // Day and DayBrief query through $GLOBALS['db'], which TaskRunner sets.
    $day = Day::record_for_api($date);
    if ($day === null || !$day['in_session']) {
        return TaskResult::skipped('the General Assembly isn\'t in session today');
    }
    $input = DayBrief::input($day);
    if ($input === null) {
        return TaskResult::skipped('the General Assembly didn\'t do anything today');
    }

    // The model, if it can be asked; and if it can't, the post is made from the day's summary.
    $quota = OpenAiQuota::shared();
    $exhausted = false;
    $complete = defined('OPENAI_KEY') && OPENAI_KEY !== '' && $quota->pausedUntil() === null
        ? OpenAiChat::completer(OPENAI_KEY, DayBrief::MODEL, 'day_post', $ctx->log, $quota, $exhausted)
        : null;

    $written = DayPost::write($input, $complete);
    if ($written === null) {
        return TaskResult::skipped('there was nothing to say about today');
    }
    if ($written['source'] === 'template') {
        $ctx->log->put('Day post: the post of ' . $date . ' was made from the day’s summary, since '
            . ($complete === null ? 'OpenAI couldn’t be asked.' : 'what the model wrote failed its checks: '
            . implode(' ', $written['problems'])), $complete === null ? 4 : 5);
    }

    $text = DayPost::text($written['text']);
    $record = Bluesky::record($text, DayPost::links($text, $day), DayPost::card($date));
    $model = $complete !== null ? DayBrief::MODEL : null;
    $metrics = ['mode' => $mode, 'source' => $written['source']];

    if ($mode === 'dry-run') {
        BlueskyPosts::add($ctx->dbh, $date, $text, $written, $model, 'dry-run');
        $ctx->log->put('Day post (dry run) would post: ' . $text, 3);
        return TaskResult::completed($metrics);
    }

    $id = BlueskyPosts::add($ctx->dbh, $date, $text, $written, $model, 'posting');
    try {
        $bluesky = new Bluesky($handle, $password);
        $bluesky->login();
        $where = $bluesky->post($record);
    } catch (RuntimeException $e) {
        BlueskyPosts::failed($ctx->dbh, $id, $e->getMessage());
        $ctx->log->put('Day post: the post of ' . $date . ' couldn’t be posted: ' . $e->getMessage(), 6);
        return TaskResult::failed('couldn’t post to Bluesky: ' . $e->getMessage());
    }
    BlueskyPosts::succeeded($ctx->dbh, $id, $where);
    $ctx->log->put('Day post: posted ' . (BlueskyPosts::url($where['uri']) ?? $where['uri']), 3);

    return TaskResult::completed($metrics);
};
