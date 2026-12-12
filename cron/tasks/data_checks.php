<?php

/**
 * DATA CHECKS
 *
 * Looks for data that can't be right (a session with no votes, a legislator on 12 committees, a
 * bill with more copatrons than there were legislators), with the checks in RsMachine\DataChecks,
 * and logs what it finds. It changes nothing: what it finds is to be fixed by hand, or by fixing
 * whatever task wrote it.
 *
 * To keep from repeating itself daily, it logs only what's changed since its last run: records
 * that a check newly finds (at the check's level, so some go to Slack), and records it no longer
 * finds. What each check found last is kept in cron/data-checks.json. Its first run, without
 * that file, reports everything.
 */

declare(strict_types=1);

use RsMachine\DataChecks;
use RsMachine\TaskContext;
use RsMachine\TaskResult;

return function (TaskContext $ctx): TaskResult {

    /** How many of a check's records are listed in the log. */
    $listed = 10;

    $list = static function (array $items) use ($listed): string {
        // Semicolons, since items can have commas and colons of their own.
        $text = implode('; ', array_slice($items, 0, $listed));
        if (count($items) > $listed) {
            $text .= '; and ' . (count($items) - $listed) . ' more';
        }
        return $text;
    };

    $state_path = $ctx->cronPath('data-checks.json');
    $previous = is_readable($state_path) ? json_decode((string) file_get_contents($state_path), true) : null;
    $first_run = !is_array($previous);
    if ($first_run) {
        $previous = [];
    }

    $placeholders = DataChecks::placeholders($ctx->dbh, $ctx->sessionId, new DateTimeImmutable('today'));

    $checks = DataChecks::checks();
    $found = [];
    $failing = 0;
    $new_total = 0;
    $errors = 0;
    foreach ($checks as $name => $check) {
        try {
            $items = DataChecks::run($ctx->dbh, $check['sql'], $placeholders);
        } catch (Throwable $e) {
            $errors++;
            $ctx->log->put('Data check (' . $name . ') could not be run: ' . $e->getMessage(), 6);
            // Keep what it found last time, so that its next run reports only what's changed.
            if (isset($previous[$name]) && is_array($previous[$name])) {
                $found[$name] = $previous[$name];
            }
            continue;
        }
        $found[$name] = $items;
        if ($items !== []) {
            $failing++;
        }

        $before = isset($previous[$name]) && is_array($previous[$name]) ? $previous[$name] : [];
        $new = array_values(array_diff($items, $before));
        $resolved = array_values(array_diff($before, $items));
        $new_total += count($new);

        /*
         * Each message reads as a sentence, with the check's problem, followed by its records and
         * then the check's name, for finding it in DataChecks:
         *   Data check: 3 new cases where people have terms that overlap, for 12 in all: person 411
         *   (njfreitas): terms 411 and 577; …. [terms_overlap]
         *   Data check: 7 fewer cases where people have terms that overlap, leaving 9. No longer
         *   found: person 411 (njfreitas): terms 411 and 577; …. [terms_overlap]
         */
        $source = ' [' . $name . ']';
        if ($new !== []) {
            $ctx->log->put('Data check: '
                . ($first_run
                    ? count($new) . ' ' . (count($new) === 1 ? 'case' : 'cases')
                    : count($new) . ' new ' . (count($new) === 1 ? 'case' : 'cases'))
                . ' where ' . $check['problem']
                . ($first_run ? '' : ', for ' . count($items) . ' in all')
                . ': ' . $list($new) . '.' . $source, $check['level']);
        }
        if ($resolved !== []) {
            $ctx->log->put('Data check: '
                . ($items === []
                    ? 'no more cases where ' . $check['problem'] . '. No longer found: '
                    : count($resolved) . ' fewer ' . (count($resolved) === 1 ? 'case' : 'cases') . ' where '
                        . $check['problem'] . ', leaving ' . count($items) . '. No longer found: ')
                . $list($resolved) . '.' . $source, 3);
        }
    }

    // Write to a temporary file and rename it, so a failed write never leaves half a file.
    $temporary = $state_path . '.' . bin2hex(random_bytes(4));
    if (
        file_put_contents($temporary, json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false
        || !rename($temporary, $state_path)
    ) {
        $ctx->log->put('Data checks couldn’t save what they found to ' . $state_path . ', so their next run '
            . 'will report it all again.', 5);
    }

    if ($errors === count($checks)) {
        return TaskResult::failed('none of the ' . $errors . ' checks could be run');
    }

    return TaskResult::completed([
        'checks' => count($checks),
        'finding_problems' => $failing,
        'new' => $new_total,
        'errors' => $errors,
    ]);
};
