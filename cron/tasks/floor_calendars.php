<?php

/**
 * FLOOR CALENDARS
 *
 * Stores the bills on each chamber's floor calendars, today's and upcoming, from LIS's API, in
 * `calendars`, so that history.php can refetch the histories of the bills on today's every half
 * hour. See RsMachine\FloorCalendars.
 */

declare(strict_types=1);

use RsMachine\FloorCalendars;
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

    $today = date('Y-m-d');
    try {
        $calendars = FloorCalendars::fetch(LIS_KEY, $ctx->lisApiSessionId, $today);
    } catch (RuntimeException $e) {
        return TaskResult::failed('couldn’t fetch the floor calendars, so the stored ones were kept: '
            . $e->getMessage());
    }

    $stored = FloorCalendars::apply($ctx->dbh, $ctx->sessionId, $calendars, $today);

    if ($stored['unknown'] !== []) {
        $ctx->log->put('The floor calendars list ' . count($stored['unknown']) . ' bills that aren’t in the '
            . 'database yet (' . implode(', ', array_slice($stored['unknown'], 0, 10))
            . (count($stored['unknown']) > 10 ? ', …' : '') . ').', 3);
    }

    return TaskResult::completed([
        'calendars' => $stored['calendars'],
        'bills'     => $stored['bills'],
        'unknown'   => count($stored['unknown']),
    ]);
};
