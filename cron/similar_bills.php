<?php

/*
 * Choose the bills from past years that are like each of the session's bills, and store them in
 * bills_similar, which the bill pages show. The rules are in richmondsunlight.com's
 * htdocs/includes/class.SimilarBills.php, which is in includes/, and its docs/similar-bills.md.
 *
 * It runs nightly, for the current session. To choose a past session's, run it with --session
 * (php cron/run.php --session=31 similar_bills).
 */

use RsMachine\TaskResult;

if (!class_exists('SimilarBills')) {
    return TaskResult::failed('includes/class.SimilarBills.php is missing, so similar bills weren\'t chosen.');
}

$start = microtime(true);
$count = SimilarBills::save(SESSION_ID);

$log->put('Chose similar bills for ' . $count . ' bills in ' . round(microtime(true) - $start) . ' seconds.', 2);

return TaskResult::completed(['bills' => $count]);
