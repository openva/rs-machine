<?php

/**
 * COMMITTEES
 *
 * Keeps the committees table in step with LIS's list of the session's committees and
 * subcommittees, during the legislative season: adding those we lack (committees reorganize, and
 * subcommittees are formed, around the start of each session), renaming those LIS has renamed,
 * updating when and where each meets, and ending those it no longer lists. See
 * RsMachine\Committees for the rules.
 *
 * Until December 2026, utilities/committees.php did this when run by hand.
 */

declare(strict_types=1);

use RsMachine\Committees;
use RsMachine\TaskContext;
use RsMachine\TaskResult;

return function (TaskContext $ctx): TaskResult {

    if (!defined('LEGISLATIVE_SEASON') || LEGISLATIVE_SEASON !== true) {
        return TaskResult::skipped('it isn\'t the legislative season');
    }
    if (!defined('LIS_KEY') || LIS_KEY === '') {
        return TaskResult::failed('LIS_KEY must be set');
    }
    if ($ctx->lisApiSessionId === '') {
        return TaskResult::failed('SESSION_LIS_API_ID must be set');
    }

    try {
        $committees = Committees::fetch(LIS_KEY, $ctx->lisApiSessionId);
        $changes = Committees::apply($ctx->dbh, $committees, date('Y-m-d'), SESSION_START);
    } catch (RuntimeException $e) {
        return TaskResult::failed($e->getMessage());
    }

    // Committees whose meeting times couldn't be fetched keep the ones stored.
    $unknown = count(array_filter($committees, static fn($c) => !array_key_exists('MeetingNote', $c)));
    if ($unknown > 0) {
        $ctx->log->put('Couldn\'t fetch the meeting times of ' . $unknown . ' of LIS\'s ' . count($committees)
            . ' committees, so their stored ones were kept.', 4);
    }

    foreach ($changes['insert'] as $committee) {
        $ctx->log->put('Added the ' . $committee['chamber'] . ' '
            . ($committee['parent_lis_id'] === null ? 'committee' : 'subcommittee') . ' '
            . $committee['name'] . ' (LIS ' . $committee['lis_id'] . ') as committee '
            . $committee['id'] . '.', 4);
    }
    foreach ($changes['update'] as $id => $set) {
        $ctx->log->put('Updated committee ' . $id . ' from LIS: ' . implode(', ', array_map(
            static fn($column, $value) => $column . ' = ' . ($value ?? 'NULL'),
            array_keys($set),
            $set
        )) . '.', 3);
    }
    if ($changes['end'] !== []) {
        $ctx->log->put('Ended committees ' . implode(', ', $changes['end'])
            . ', which LIS no longer lists.', 4);
    }

    return TaskResult::completed([
        'added'   => count($changes['insert']),
        'updated' => count($changes['update']),
        'ended'   => count($changes['end']),
        'meeting_times_unknown' => $unknown,
    ]);
};
