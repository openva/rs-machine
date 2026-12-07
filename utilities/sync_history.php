<?php

/*
 * Make a finished session's bill histories match LIS's API: keep the entries that match, take
 * LIS's wording, remove what LIS doesn't list, and add what we lack. Then translate the session's
 * statuses again, set outcomes, and clear the changed bills' cached records. See
 * RsMachine\HistorySync.
 *
 * Without --apply, it only reports what it would change. It makes two API requests per bill
 * either way, so a whole session takes about 15 minutes; --limit=<n> looks at only the first n
 * bills, and --bills=<numbers> at only those (e.g. --bills=hb1661,sb230).
 *
 * It refuses a session whose outcomes aren't final (see RsMachine\SessionPhase), since history.php
 * keeps those up to date.
 *
 * Usage: php utilities/sync_history.php [--apply] [--verbose] [--limit=<n>] [--bills=<numbers>]
 *        <session ID>
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

use RsMachine\BillCache;
use RsMachine\HistorySync;
use RsMachine\SessionPhase;
use RsMachine\StatusTranslation;

$usage = "Usage: php utilities/sync_history.php [--apply] [--verbose] [--limit=<n>] [--bills=<numbers>] <session ID>\n";
$apply = false;
$verbose = false;
$limit = null;
$only = null;
$session_id = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
    } elseif ($arg === '--verbose') {
        $verbose = true;
    } elseif (preg_match('/^--limit=(\d+)$/', $arg, $m) === 1) {
        $limit = (int) $m[1];
    } elseif (preg_match('/^--bills=([a-z0-9,]+)$/i', $arg, $m) === 1) {
        $only = array_map('strtolower', explode(',', $m[1]));
    } elseif (preg_match('/^\d+$/', $arg) === 1 && $session_id === null) {
        $session_id = (int) $arg;
    } else {
        fwrite(STDERR, $usage);
        exit(1);
    }
}
if ($session_id === null || $session_id === 0) {
    fwrite(STDERR, $usage);
    exit(1);
}

$dbh = (new Database())->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stmt = $dbh->prepare('SELECT id, year, lis_id, date_ended FROM sessions WHERE id = ?');
$stmt->execute([$session_id]);
$session = $stmt->fetch(PDO::FETCH_ASSOC);
if ($session === false || (string) $session['lis_id'] === '') {
    fwrite(STDERR, 'There is no session ' . $session_id . " with a LIS ID.\n");
    exit(1);
}
$phase = SessionPhase::determine($session['date_ended'], new DateTimeImmutable('today'));
if ((defined('SESSION_ID') && (int) SESSION_ID === $session_id) || $phase->phase !== SessionPhase::FINAL) {
    fwrite(STDERR, 'Session ' . $session_id . "'s outcomes aren't final, so history.php keeps its history.\n");
    exit(1);
}
$session_code = '20' . $session['lis_id'];

/**
 * A request to LIS's API, tried three times.
 */
function lis_api(string $path, array $query): ?array
{
    for ($try = 1; $try <= 3; $try++) {
        $ch = curl_init('https://lis.virginia.gov' . $path . '?' . http_build_query($query));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['WebAPIKey: ' . LIS_KEY, 'Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body !== false && $status === 200) {
            $json = json_decode((string) $body, true);
            if (is_array($json)) {
                return $json;
            }
        }
        sleep(2 * $try);
    }

    return null;
}

// LIS's IDs for the session's legislation, by our bill numbers.
$list = lis_api('/Legislation/api/getlegislationsessionlistasync', ['sessionCode' => $session_code]);
$lis_ids = [];
foreach ($list['Legislations'] ?? [] as $item) {
    if (isset($item['LegislationNumber'], $item['LegislationID'])) {
        $lis_ids[strtolower(trim((string) $item['LegislationNumber']))] = (int) $item['LegislationID'];
    }
}
if ($lis_ids === []) {
    fwrite(STDERR, 'LIS listed no legislation for session ' . $session_code . ".\n");
    exit(1);
}

$stmt = $dbh->prepare('SELECT id, number FROM bills WHERE session_id = ? ORDER BY id');
$stmt->execute([$session_id]);
$bills = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
if ($only !== null) {
    $bills = array_filter($bills, static fn($number) => in_array($number, $only, true));
}
if ($limit !== null) {
    $bills = array_slice($bills, 0, $limit, true);
}

$select = $dbh->prepare('SELECT id, status, date, translation, chamber, lis_vote_id, date_created
    FROM bills_status WHERE bill_id = ? AND session_id = ?');
$import = new Import(new Log());
$before = $apply ? BillCache::fingerprints($dbh, $session_id) : [];
$totals = ['bills' => 0, 'changed' => 0, 'unlisted' => 0, 'empty' => 0, 'kept' => 0,
    'delete' => 0, 'update' => 0, 'insert' => 0];
$examples = [];
$changed_bills = [];
$started = microtime(true);

foreach ($bills as $bill_id => $number) {
    $totals['bills']++;
    if ($totals['bills'] % 250 === 0) {
        fwrite(STDERR, $totals['bills'] . ' of ' . count($bills) . ' bills, '
            . round(microtime(true) - $started) . "s\n");
    }
    if (!isset($lis_ids[$number])) {
        $totals['unlisted']++;
        continue;
    }

    $history = lis_api('/LegislationEvent/api/GetPublicLegislationEventHistoryListAsync',
        ['legislationId' => $lis_ids[$number], 'sessionCode' => $session_code]);
    $events = array_values(array_filter(
        $history['LegislationEvents'] ?? [],
        static fn($event) => is_array($event) && empty($event['DeletionDate'])
    ));
    if ($events === []) {
        $totals['empty']++;
        continue;
    }
    $select->execute([$bill_id, $session_id]);
    $stored = $select->fetchAll(PDO::FETCH_ASSOC);
    $plan = HistorySync::plan($stored, $import->normalize_status_history($events));

    $totals['kept'] += count($stored) - count($plan['delete']);
    foreach (['delete', 'update', 'insert'] as $kind) {
        $totals[$kind] += count($plan[$kind]);
    }
    if ($plan['delete'] === [] && $plan['update'] === [] && $plan['insert'] === []) {
        continue;
    }
    $totals['changed']++;
    $changed_bills[] = (int) $bill_id;

    if ($verbose || count($examples) < 10) {
        $byId = array_column($stored, null, 'id');
        $lines = [$number . ':'];
        foreach ($plan['delete'] as $id) {
            $lines[] = '  - ' . substr((string) $byId[$id]['date'], 0, 10) . ' ' . $byId[$id]['status'];
        }
        foreach ($plan['update'] as $id => $set) {
            $lines[] = '  ~ ' . substr((string) $byId[$id]['date'], 0, 10) . ' ' . $byId[$id]['status']
                . ' => ' . json_encode($set);
        }
        foreach ($plan['insert'] as $entry) {
            $lines[] = '  + ' . substr($entry['date'], 0, 10) . ' ' . $entry['status'];
        }
        $examples[] = implode("\n", $lines);
    }

    if ($apply) {
        HistorySync::apply($dbh, (int) $bill_id, $session_id, $plan);
    }
}

echo implode("\n", $examples), ($examples === [] ? '' : "\n\n");
echo 'Session ' . $session_id . ' (' . $session['year'] . '): ' . $totals['bills'] . ' bills, '
    . $totals['changed'] . ' to change; ' . $totals['kept'] . ' entries kept, ' . $totals['update']
    . ' of them reworded or retimed, ' . $totals['delete'] . ' removed, ' . $totals['insert'] . " added.\n";
if ($totals['unlisted'] > 0 || $totals['empty'] > 0) {
    echo $totals['unlisted'] . ' bills not listed by LIS, and ' . $totals['empty']
        . " with no history from it (or a failed request), were left alone.\n";
}

if (!$apply) {
    echo "Nothing was changed. Run again with --apply to change it.\n";
    exit(0);
}

$translated = StatusTranslation::apply($dbh, $session_id);
$outcomes = StatusTranslation::setOutcomes($dbh, $session_id, false);
$changed_bills = array_unique(array_merge(
    $changed_bills,
    BillCache::changed($before, BillCache::fingerprints($dbh, $session_id))
));
$mc = null;
if (class_exists('Memcached') && defined('MEMCACHED_SERVER') && MEMCACHED_SERVER !== '') {
    $mc = new Memcached();
    $mc->addServer(MEMCACHED_SERVER, defined('MEMCACHED_PORT') ? MEMCACHED_PORT : 11211);
}
BillCache::forget($mc, $changed_bills);
echo 'Translated ' . $translated . ' entries, changed ' . $outcomes . ' outcomes, and cleared '
    . count($changed_bills) . " bills' cached records.\n";
