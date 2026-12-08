<?php

/*
 * Remove the backslashes that some stored text still has from long-ago escaping (O\'Bannon,
 * \'occupational disease\'), from bills' catch lines and summaries and from people's names.
 *
 * Exports and messages used to undo it with stripslashes() each time they read the text. This
 * applies the same stripslashes() to the stored text once, so that they no longer need to, and the
 * exports don't change. In December 2026, eight records had backslashes: seven 2025 summaries, one
 * legislator's name, and two older summaries with stray ones. Text is changed only where it has a
 * backslash, and the website's cached copy of each changed bill and legislator is cleared.
 *
 * Without --apply, it only reports what it would change. It's safe to rerun.
 *
 * Usage: php utilities/unescape_text.php [--apply]
 */

use RsMachine\BillCache;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

$apply = in_array('--apply', array_slice($argv, 1), true);

$dbh = (new Database())->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$mc = null;
if (defined('MEMCACHED_SERVER') && MEMCACHED_SERVER !== '' && class_exists('Memcached')) {
    $mc = new Memcached();
    $mc->addServer(MEMCACHED_SERVER, (int) MEMCACHED_PORT);
}

/*
 * The tables and columns to fix, and how each row is identified in the report.
 */
$targets = [
    'bills' => [
        'columns' => ['catch_line', 'summary'],
        'label' => 'CONCAT(sessions.year, " ", bills.number)',
        'join' => 'LEFT JOIN sessions ON bills.session_id = sessions.id',
    ],
    'people' => [
        'columns' => ['name'],
        'label' => 'people.shortname',
        'join' => '',
    ],
];

$changed = ['bills' => [], 'people' => []];
foreach ($targets as $table => $target) {
    $has_backslash = implode(' OR ', array_map(
        static fn (string $column): string => 'INSTR(' . $table . '.' . $column . ', CHAR(92)) > 0',
        $target['columns']
    ));
    $rows = $dbh->query(
        'SELECT ' . $table . '.id, ' . $target['label'] . ' AS label, '
        . implode(', ', array_map(static fn (string $c): string => $table . '.' . $c, $target['columns']))
        . ' FROM ' . $table . ' ' . $target['join'] . ' WHERE ' . $has_backslash
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $updates = [];
        foreach ($target['columns'] as $column) {
            if ($row[$column] !== null && str_contains($row[$column], '\\')) {
                $fixed = stripslashes($row[$column]);
                if ($fixed !== $row[$column]) {
                    $updates[$column] = $fixed;
                }
            }
        }
        if ($updates === []) {
            continue;
        }

        echo ($apply ? 'Fixing ' : 'Would fix ') . $table . ' ' . $row['label'] . ': '
            . implode(', ', array_keys($updates)) . "\n";
        $changed[$table][] = (int) $row['id'];

        if ($apply) {
            $sets = implode(', ', array_map(static fn (string $c): string => $c . ' = :' . $c, array_keys($updates)));
            $statement = $dbh->prepare('UPDATE ' . $table . ' SET ' . $sets . ' WHERE id = :id');
            $parameters = [':id' => $row['id']];
            foreach ($updates as $column => $value) {
                $parameters[':' . $column] = $value;
            }
            $statement->execute($parameters);
        }
    }
}

if ($apply) {
    BillCache::forget($mc, $changed['bills']);
    if ($mc !== null) {
        foreach ($changed['people'] as $person_id) {
            $mc->delete('legislator-' . $person_id);
        }
    }
}

echo count($changed['bills']) . ' bills and ' . count($changed['people']) . ' people '
    . ($apply ? 'fixed.' : 'would be fixed. Run with --apply to fix them.') . "\n";
