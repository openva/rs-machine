<?php

/**
 * DAILY EMAIL
 *
 * Each evening that the General Assembly did anything, emails what it did that day (its day page,
 * /day/YYYY-MM-DD/: the day's brief and highlights) to everybody who's signed up for it and
 * confirmed their address. The work is DailyEmail::run()'s, in includes/ (from
 * richmondsunlight.com), which also has the signup form, the confirmation, and unsubscribing. It
 * runs at the same time as the portfolio email, after day_highlights and day_briefs have done the
 * day.
 *
 * DAILY_EMAIL (in settings) decides what it does:
 *
 *   off        Nothing.
 *   dry-run    Logs who would get it, and sends nothing, nor records anything. The default.
 *   allowlist  Sends only to the user IDs in DAILY_EMAIL_ALLOWLIST (separated by commas).
 *   on         Sends to everybody who's signed up and confirmed.
 *
 * Mail goes through SMTP_HOST, if it's set, and otherwise PHP's mail().
 */

declare(strict_types=1);

use RsMachine\TaskContext;
use RsMachine\TaskResult;

return function (TaskContext $ctx): TaskResult {

    if (!defined('LEGISLATIVE_SEASON') || LEGISLATIVE_SEASON !== true) {
        return TaskResult::skipped('it isn\'t the legislative season');
    }

    $mode = defined('DAILY_EMAIL') ? (string) DAILY_EMAIL : 'dry-run';
    if ($mode === 'off') {
        return TaskResult::skipped('DAILY_EMAIL is off');
    }
    if (!in_array($mode, ['dry-run', 'allowlist', 'on'], true)) {
        return TaskResult::failed('DAILY_EMAIL is "' . $mode . '"; it must be off, dry-run, allowlist, or on');
    }
    if (!class_exists('DailyEmail')) {
        return TaskResult::failed('DailyEmail is unavailable; is includes/ up to date?');
    }

    $options = [];
    if ($mode === 'allowlist') {
        $ids = defined('DAILY_EMAIL_ALLOWLIST') ? (string) DAILY_EMAIL_ALLOWLIST : '';
        $options['only'] = array_values(array_filter(array_map(intval(...), explode(',', $ids))));
        if (count($options['only']) === 0) {
            return TaskResult::skipped('DAILY_EMAIL is allowlist, but DAILY_EMAIL_ALLOWLIST is empty');
        }
    }

    $dry_run = $mode === 'dry-run';
    $mailer = $dry_run ? new RecordingMailer() : new PhpMailerMailer();
    $options['dry_run'] = $dry_run;

    // DailyEmail queries through $GLOBALS['db'], which TaskRunner sets.
    $counts = DailyEmail::run($mailer, new DateTimeImmutable(), $options);

    if ($counts['day'] === null) {
        return TaskResult::skipped('the General Assembly didn\'t do anything today');
    }

    if ($dry_run) {
        // Addresses are shortened (j…@example.com), since the log is kept in the database.
        foreach ($mailer->messages as $message) {
            $to = preg_replace('/^(.).*@/u', '$1…@', $message['to']);
            $ctx->log->put('Daily email (dry run) would send ' . $to . ': ' . $message['subject'], 3);
        }
    }

    $metrics = ['mode' => $mode] + $counts;

    // Nobody got the message they should have: that's worth knowing about at once.
    if ($counts['failed'] > 0 && $counts['sent'] === 0) {
        $ctx->log->put('Daily email: all ' . $counts['failed'] . ' messages failed to send.', 6);
        return TaskResult::failed('every one of the ' . $counts['failed'] . ' messages failed to send');
    }
    if ($counts['failed'] > 0) {
        $ctx->log->put('Daily email: ' . $counts['failed'] . ' of ' . ($counts['sent'] + $counts['failed'])
            . ' messages failed to send.', 5);
    }

    return TaskResult::completed($metrics);
};
