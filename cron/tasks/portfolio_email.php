<?php

/**
 * PORTFOLIO EMAIL
 *
 * Each evening of the legislative season, emails each Photosynthesis user whose portfolios are set
 * to send email (notify = "daily") what happened to their bills since their last message. The work
 * is PortfolioDigest::run()'s, in includes/ (from richmondsunlight.com; see its
 * docs/portfolios.md). This replaces cron/ps_send_emails.php, which was never scheduled.
 *
 * PORTFOLIO_EMAIL (in settings) decides what it does:
 *
 *   off        Nothing.
 *   dry-run    Logs who would get what (each message's address, subject, and how many bills), and
 *              sends nothing, nor records anything. The default.
 *   allowlist  Sends only to the user IDs in PORTFOLIO_EMAIL_ALLOWLIST (separated by commas).
 *   on         Sends to everybody.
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

    $mode = defined('PORTFOLIO_EMAIL') ? (string) PORTFOLIO_EMAIL : 'dry-run';
    if ($mode === 'off') {
        return TaskResult::skipped('PORTFOLIO_EMAIL is off');
    }
    if (!in_array($mode, ['dry-run', 'allowlist', 'on'], true)) {
        return TaskResult::failed('PORTFOLIO_EMAIL is "' . $mode . '"; it must be off, dry-run, allowlist, or on');
    }
    if (!class_exists('PortfolioDigest')) {
        return TaskResult::failed('PortfolioDigest is unavailable; is includes/ up to date?');
    }

    $options = [];
    if ($mode === 'allowlist') {
        $ids = defined('PORTFOLIO_EMAIL_ALLOWLIST') ? (string) PORTFOLIO_EMAIL_ALLOWLIST : '';
        $options['only'] = array_values(array_filter(array_map(intval(...), explode(',', $ids))));
        if (count($options['only']) === 0) {
            return TaskResult::skipped('PORTFOLIO_EMAIL is allowlist, but PORTFOLIO_EMAIL_ALLOWLIST is empty');
        }
    }

    $dry_run = $mode === 'dry-run';
    $mailer = $dry_run ? new RecordingMailer() : new PhpMailerMailer();
    $options['dry_run'] = $dry_run;

    // PortfolioDigest queries through $GLOBALS['db'], which TaskRunner sets.
    $counts = PortfolioDigest::run($mailer, new DateTimeImmutable(), $options);

    if ($dry_run) {
        // Addresses are shortened (j…@example.com), since the log is kept in the database.
        foreach ($mailer->messages as $message) {
            $to = preg_replace('/^(.).*@/u', '$1…@', $message['to']);
            $ctx->log->put('Portfolio email (dry run) would send ' . $to . ': ' . $message['subject'], 3);
        }
    }

    $metrics = ['mode' => $mode] + $counts;

    // Nobody got the message they should have: that's worth knowing about at once.
    if ($counts['failed'] > 0 && $counts['sent'] === 0) {
        $ctx->log->put('Portfolio email: all ' . $counts['failed'] . ' messages failed to send.', 6);
        return TaskResult::failed('every one of the ' . $counts['failed'] . ' messages failed to send');
    }
    if ($counts['failed'] > 0) {
        $ctx->log->put('Portfolio email: ' . $counts['failed'] . ' of ' . ($counts['sent'] + $counts['failed'])
            . ' messages failed to send (see email_log).', 5);
    }

    return TaskResult::completed($metrics);
};
