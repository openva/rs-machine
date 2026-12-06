<?php

/*
 * Choose each bill's related bills, for the session, and store them in bills_related, which the
 * bill pages show, through the API. The rules are in richmondsunlight.com's
 * htdocs/includes/class.RelatedBills.php, which is in includes/, and its docs/code-references.md
 * (Phase 5).
 *
 * It runs nightly, after code_placement, for the current session. To choose a past session's, run
 * it with --session (php cron/run.php --session=32 related_bills).
 */

use RsMachine\TaskResult;

if (!class_exists('RelatedBills')) {
    return TaskResult::failed('includes/class.RelatedBills.php is missing, so related bills weren\'t chosen.');
}

$start = microtime(true);
$count = RelatedBills::save(SESSION_ID);

$log->put('Chose related bills for ' . $count . ' bills in ' . round(microtime(true) - $start) . ' seconds.', 2);

return TaskResult::completed(['bills' => $count]);
