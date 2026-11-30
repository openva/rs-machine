<?php

/*
 * Repair bill text stored before Import::sanitize_bill_text() understood LIS's text of 2025 on
 * (bills_full_text.text, and its copy, bills.full_text). See RsMachine\BillTextRepair.
 *
 * Without --apply, it only reports what it would repair, with a few examples. Deploy the fixed
 * sanitize_bill_text() first, or text fetched afterward will need repairing too.
 *
 * Usage: php utilities/repair_bill_text.php [--apply]
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

use RsMachine\BillCache;
use RsMachine\BillTextRepair;

$args = array_slice($argv, 1);
$apply = $args === ['--apply'];
if (!$apply && $args !== []) {
    fwrite(STDERR, "Usage: php utilities/repair_bill_text.php [--apply]\n");
    exit(1);
}

$dbh = (new Database())->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$mc = null;
if ($apply && class_exists('Memcached') && defined('MEMCACHED_SERVER') && MEMCACHED_SERVER !== '') {
    $mc = new Memcached();
    $mc->addServer(MEMCACHED_SERVER, defined('MEMCACHED_PORT') ? MEMCACHED_PORT : 11211);
}

// Each table's text, and the bill it belongs to. Only text with a title, or a </ins>, can need
// repairing.
$tables = [
    'bills_full_text' => ['text' => 'text', 'bill_id' => 'bill_id'],
    'bills' => ['text' => 'full_text', 'bill_id' => 'id'],
];

const BATCH = 500;
const EXAMPLES = 3;

$bill_ids = [];
foreach ($tables as $table => $columns) {
    $text = $columns['text'];
    $select = $dbh->prepare('SELECT t.id, t.' . $columns['bill_id'] . ' AS bill_id, t.' . $text . ' AS text,
            sessions.year
        FROM ' . $table . ' AS t
        LEFT JOIN bills ON bills.id = t.' . $columns['bill_id'] . '
        LEFT JOIN sessions ON sessions.id = bills.session_id
        WHERE t.id > ? AND (t.' . $text . ' LIKE \'<p class="ldtitle">%\' OR t.' . $text . ' LIKE \'%</ins>%\')
        ORDER BY t.id
        LIMIT ' . BATCH);
    $update = $dbh->prepare('UPDATE ' . $table . ' SET ' . $text . ' = ? WHERE id = ? AND ' . $text . ' = ?');

    $by_year = [];
    $examples = 0;
    $last_id = 0;
    do {
        $select->execute([$last_id]);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $last_id = (int) $row['id'];
            $repaired = BillTextRepair::repair($row['text']);
            if ($repaired === $row['text']) {
                continue;
            }

            $year = $row['year'] ?? 'no session';
            $by_year[$year] = ($by_year[$year] ?? 0) + 1;
            $bill_ids[(int) $row['bill_id']] = true;

            // Where the repair begins, and what follows, before and after.
            if (!$apply && $examples < EXAMPLES) {
                $examples++;
                $start = max(0, strspn($row['text'] ^ $repaired, "\0") - 100);
                echo "\n" . $table . ' ' . $row['id'] . ' (' . $year . '), from character ' . $start . ", before:\n"
                    . substr($row['text'], $start, 300) . "\nafter:\n" . substr($repaired, $start, 300) . "\n";
            }

            // Unless the text has changed since it was read (cron/full_text.php may store new text).
            if ($apply) {
                $update->execute([$repaired, $row['id'], $row['text']]);
            }
        }
    } while (count($rows) === BATCH);

    ksort($by_year);
    echo "\n" . $table . ': ' . array_sum($by_year) . ' to repair'
        . ($by_year === [] ? '' : ' (' . implode(', ', array_map(
            static fn($year, $count) => $year . ': ' . $count,
            array_keys($by_year),
            $by_year
        )) . ')')
        . ($apply ? ', repaired' : '') . ".\n";
}

if ($apply) {
    BillCache::forget($mc, array_keys($bill_ids));
    echo 'Forgot the cached records of ' . count($bill_ids) . " bills.\n";
} else {
    echo "Nothing was changed. Run again with --apply to repair them.\n";
}
