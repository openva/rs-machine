<?php

/**
 * Fetch bill status history from the LIS API and persist it to bills_status for the current
 * session.
 *
 * A bill's history is fetched when LIS's status for it changes, and also, about once a day, when
 * it hasn't, because many events don't change the status (see RsMachine\HistoryRefresh): every 20
 * minutes for the bills being acted on in committee today, every 30 for those on today's floor
 * calendars, and about once a day for the rest.
 *
 * The bills whose history changed then have their statuses and outcomes translated from it right
 * away (see RsMachine\StatusTranslation), rather than waiting for cleanup.php's hourly run.
 */

use RsMachine\BillCache;
use RsMachine\HistoryRefresh;
use RsMachine\StateFile;
use RsMachine\StatusTranslation;

$log = new Log();
$import = new Import($log);

$mc = null;
if (MEMCACHED_SERVER !== '' && class_exists('Memcached')) {
    $mc = new Memcached();
    $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
}

// Fetch the current statuses from the LIS API for this session.
$remoteStatuses = $import->get_legislation_session_statuses();
if (empty($remoteStatuses)) {
    return \RsMachine\TaskResult::failed('the LIS API returned no list of bills’ statuses');
}

// Build current status map keyed by LegislationID.
$currentById = [];
foreach ($remoteStatuses as $remote) {
    $lisId = $remote['legislation_id'] ?? null;
    if ($lisId === null) {
        continue;
    }

    $status = is_string($remote['status'] ?? null) ? trim($remote['status']) : null;
    $number = is_string($remote['number'] ?? null) ? trim($remote['number']) : null;

    $currentById[(int)$lisId] = [
        'lis_id' => (int)$lisId,
        'number' => $number,
        'status' => $status,
    ];
}

$cacheFile = __DIR__ . '/bill-statuses.json';
$changedLisIds = $import->detect_changed_legislation_statuses($currentById, $cacheFile);

$pdo = new Database()->connect();
if (!$pdo instanceof PDO) {
    $log->put('Unable to connect to database; aborting history update.', 8);
    return false;
}

// bills.php takes bills' LIS IDs from GetLegislationIdsListAsync, which omits some bills (1,523 of
// 2025's 3,512), and bills without one never had their history fetched. This list is complete, so
// fill in any that are missing from it.
$lisIdsByNumber = [];
foreach ($currentById as $lisId => $remote) {
    if ($remote['number'] !== null && $remote['number'] !== '') {
        $lisIdsByNumber[strtolower($remote['number'])] = $lisId;
    }
}
$stmt = $pdo->prepare('SELECT id, number FROM bills WHERE session_id = ? AND lis_id IS NULL');
$stmt->execute([SESSION_ID]);
$setLisId = $pdo->prepare('UPDATE IGNORE bills SET lis_id = ?, date_modified = date_modified
    WHERE id = ? AND lis_id IS NULL');
$filledIn = 0;
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $bill) {
    if (isset($lisIdsByNumber[$bill['number']])) {
        $setLisId->execute([$lisIdsByNumber[$bill['number']], $bill['id']]);
        $filledIn += $setLisId->rowCount();
    }
}
if ($filledIn > 0) {
    $log->put('Filled in the LIS IDs of ' . $filledIn . ' bills that had none.', 3);
}

// This session's bills, keyed by LIS legislation ID.
$stmt = $pdo->prepare('SELECT id, number, lis_id FROM bills WHERE session_id = ? AND lis_id IS NOT NULL');
$stmt->execute([SESSION_ID]);
$billsByLisId = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $bill) {
    $billsByLisId[(int) $bill['lis_id']] = $bill;
}

// LIS lists a new bill hours before BILLS.CSV does, so a changed bill may not be in the database
// yet. Leave its status out of the cache, so that it still counts as changed once it's added.
$unmatched = array_diff($changedLisIds, array_keys($billsByLisId));
foreach ($unmatched as $lisId) {
    unset($currentById[$lisId]);
}
if ($unmatched !== []) {
    $log->put(count($unmatched) . ' bills whose status changed aren’t in the database yet, so their '
        . 'history will be fetched once they are.', 2);
}
$changedLisIds = array_values(array_intersect($changedLisIds, array_keys($billsByLisId)));

$fetchedFile = __DIR__ . '/bill-history-fetched.json';
$lastFetched = StateFile::load($fetchedFile);

// Refetch the bills being acted on today, whose events (a subcommittee's recommendation, say) often
// don't change their status, every 20 minutes: those on a Senate committee's docket, and those
// awaiting a House committee that meets today.
$todayLisIds = HistoryRefresh::dueToday(
    $lastFetched,
    array_diff(
        array_intersect(HistoryRefresh::onTodaysAgenda($pdo, SESSION_ID, date('Y-m-d')), array_keys($billsByLisId)),
        $changedLisIds
    ),
    time()
);

// And every 30 minutes, those on today's floor calendars. (If they can't be read, the rest of the
// run carries on without them.)
try {
    $onTheFloor = HistoryRefresh::onTodaysCalendars($pdo, SESSION_ID, date('Y-m-d'));
} catch (PDOException $e) {
    $onTheFloor = [];
    $log->put('Unable to read today’s floor calendars, so their bills weren’t refetched: '
        . $e->getMessage(), 4);
}
$floorLisIds = HistoryRefresh::dueOnTheFloor(
    $lastFetched,
    array_diff(array_intersect($onTheFloor, array_keys($billsByLisId)), $changedLisIds, $todayLisIds),
    time()
);

// And a few other bills whose status hasn't changed, those fetched longest ago.
$refreshLisIds = HistoryRefresh::due(
    $lastFetched,
    array_diff(array_keys($billsByLisId), $changedLisIds, $todayLisIds, $floorLisIds),
    time()
);

$count = $pdo->prepare('SELECT COUNT(*) FROM bills_status WHERE bill_id = ?');

$updatedBillIds = [];
$failedLisIds = [];

// Get each bill's status history.
$changed = array_flip($changedLisIds);
foreach (array_merge($changedLisIds, $todayLisIds, $floorLisIds, $refreshLisIds) as $lisId) {
    $bill = $billsByLisId[$lisId];

    // Get this bill's status history from the LIS API.
    $raw_history = $import->get_bill_status_history($bill['lis_id']);
    if (empty($raw_history)) {
        $log->put('No status history returned for ' . strtoupper($bill['number']) . ' (LegislationID ' . $bill['lis_id'] . ')', 2);
        $failedLisIds[] = (int) $bill['lis_id'];
        continue;
    }

    // Get the bits of the bill's status history that we actually want.
    $normalized_history = $import->normalize_status_history($raw_history);
    if (empty($normalized_history)) {
        $log->put('Normalized history empty for ' . strtoupper($bill['number']) . '; skipping.', 2);
        $failedLisIds[] = (int) $bill['lis_id'];
        continue;
    }

    // Store the status history in the database.
    $count->execute([$bill['id']]);
    $before = (int) $count->fetchColumn();
    $persisted = $import->store_status_history($bill['id'], $normalized_history, SESSION_ID);
    if ($persisted > 0) {
        $lastFetched[$lisId] = time();
        $count->execute([$bill['id']]);
        if (isset($changed[$lisId]) || (int) $count->fetchColumn() !== $before) {
            $updatedBillIds[] = (int) $bill['id'];
        }
    } else {
        $log->put('Failed to store status history for ' . strtoupper($bill['number']), 4);
        $failedLisIds[] = (int) $bill['lis_id'];
    }
}

// Remove failed bills from the cache so they are retried on the next run.
foreach ($failedLisIds as $failedId) {
    unset($currentById[$failedId]);
}

$import->write_status_cache($currentById, $cacheFile);
if (!StateFile::save($fetchedFile, $lastFetched, array_keys($billsByLisId))) {
    $log->put('Unable to write ' . $fetchedFile, 5);
}

// Translate the updated bills' statuses from their new history, and set their outcomes to match,
// then clear their cached records, which are out of date even if their statuses aren't.
$translated = 0;
if ($updatedBillIds !== []) {
    try {
        $translated = StatusTranslation::apply($pdo, SESSION_ID, $updatedBillIds);
        StatusTranslation::setOutcomes($pdo, SESSION_ID, true, null, $updatedBillIds);
    } catch (PDOException $e) {
        $log->put('Unable to translate the statuses of the bills whose history changed, so cleanup '
            . 'will: ' . $e->getMessage(), 4);
    }
    BillCache::forget($mc, $updatedBillIds);
}

$log->put('Fetched the history of ' . count($changedLisIds) . ' bills whose status changed, '
    . count($todayLisIds) . ' on today’s committee agendas, ' . count($floorLisIds) . ' on today’s floor '
    . 'calendars, and ' . count($refreshLisIds) . ' others; '
    . count($updatedBillIds) . ' were updated, with ' . $translated . ' entries translated.', 2);
