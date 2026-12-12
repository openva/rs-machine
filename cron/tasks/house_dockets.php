<?php

/**
 * HOUSE DOCKETS
 *
 * Stores the bills on the dockets of the House's committees and subcommittees, today's and the
 * coming week's, in `dockets`, from the agendas on the House's website that LIS's schedule links
 * to. LIS publishes only the Senate's dockets, which cron/dockets.php stores. See
 * RsMachine\HouseDockets.
 */

declare(strict_types=1);

use RsMachine\HouseDockets;
use RsMachine\TaskContext;
use RsMachine\TaskResult;

return function (TaskContext $ctx): TaskResult {

    if (!defined('LEGISLATIVE_SEASON') || LEGISLATIVE_SEASON !== true) {
        return TaskResult::skipped('it isn\'t the legislative season');
    }
    if (!defined('LIS_KEY') || LIS_KEY === '') {
        return TaskResult::failed('LIS_KEY must be set');
    }

    $committees = HouseDockets::committees($ctx->dbh);
    if ($committees['numbers'] === []) {
        return TaskResult::failed('no committees were found, so agendas could not be matched to them');
    }

    try {
        $schedule = HouseDockets::schedule(LIS_KEY);
    } catch (RuntimeException $e) {
        return TaskResult::failed('couldn’t fetch LIS’s schedule, so the stored dockets were kept: '
            . $e->getMessage());
    }

    $from = date('Y-m-d');
    $through = date('Y-m-d', strtotime($from . ' +' . HouseDockets::DAYS_AHEAD . ' days'));
    $found = HouseDockets::agendas($schedule, $committees, $from, $through);

    if ($found['unmatched'] !== []) {
        $ctx->log->put('LIS’s schedule lists House agendas of committees we don’t have: '
            . implode(', ', $found['unmatched']) . '.', 4);
    }

    $agendas = [];
    $errors = [];
    foreach ($found['agendas'] as $i => $agenda) {
        if ($i > 0) {
            sleep(HouseDockets::PAUSE);
        }
        try {
            $agenda['bills'] = HouseDockets::bills(HouseDockets::fetch($agenda['agenda']), $ctx->lisSessionId);
            if ($agenda['bills'] === null) {
                $errors[] = HouseDockets::AGENDA_URL . $agenda['agenda'] . ' doesn’t look like an agenda';
            }
        } catch (RuntimeException $e) {
            $agenda['bills'] = null;
            $errors[] = $e->getMessage();
        }
        $agendas[] = $agenda;
    }

    $stored = HouseDockets::apply($ctx->dbh, $ctx->sessionId, $agendas, $from, $through);

    if ($stored['unknown'] !== []) {
        $ctx->log->put('The House’s agendas list ' . count($stored['unknown']) . ' bills that aren’t in the '
            . 'database yet (' . implode(', ', array_slice($stored['unknown'], 0, 10))
            . (count($stored['unknown']) > 10 ? ', …' : '') . ').', 3);
    }

    if ($errors !== []) {
        return TaskResult::failed('stored ' . $stored['agendas'] . ' of the House’s ' . count($agendas)
            . ' agendas, but couldn’t read ' . count($errors) . ', whose stored dockets were kept: '
            . implode('; ', array_slice($errors, 0, 3)) . (count($errors) > 3 ? '; …' : ''));
    }

    return TaskResult::completed([
        'agendas' => $stored['agendas'],
        'bills'   => $stored['bills'],
        'unknown' => count($stored['unknown']),
    ]);
};
