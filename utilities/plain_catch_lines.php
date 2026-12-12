<?php

/*
 * Make every stored catch line plain text, as Import::plain_catch_line() makes new ones.
 *
 * From 2024 until December 2026, catch lines were stored as HTML (run through HTML Purifier, so
 * "&" was stored as "&amp;"), and before then as plain text, but for a few with markup: italics or
 * underlining for the titles of publications, and three 2021 resolutions whose markup was encoded
 * ("Commending &lt;i&gt;The Virginian-Pilot&lt;/i&gt;."). They're now all stored as plain text,
 * which the website escapes. Each is converted until converting it changes nothing more, which
 * takes two passes for those three. Runs of spaces become one, too.
 *
 * As of December 2026, this changes 1,936 catch lines: 1,525 with "&amp;" (6 of them with doubled
 * spaces too), 395 with only doubled spaces, 11 with markup, and 5 with encoded markup (three
 * resolutions, two of them stored twice). The website's cached copy of each changed bill is
 * cleared.
 *
 * Run it once the website's code that escapes catch lines is deployed (its includes/ must have
 * Import::plain_catch_line()). Until it's run, pages show the "&amp;" of catch lines stored as
 * HTML.
 *
 * Without --apply, it only reports what it would change. It's safe to rerun.
 *
 * Usage: php utilities/plain_catch_lines.php [--apply]
 */

use RsMachine\BillCache;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

if (!method_exists('Import', 'plain_catch_line')) {
    fwrite(STDERR, "includes/ lacks Import::plain_catch_line(); deploy the website's code first.\n");
    exit(1);
}

$apply = in_array('--apply', array_slice($argv, 1), true);

$dbh = new Database()->connect();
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

/**
 * A stored catch line as plain text: converted until converting it changes nothing.
 */
function fullyPlain(string $catch_line): string
{
    for ($pass = 0; $pass < 3; $pass++) {
        $plain = Import::plain_catch_line($catch_line);
        if ($plain === $catch_line) {
            break;
        }
        $catch_line = $plain;
    }
    return $catch_line;
}

// Only catch lines with something to convert: an ampersand, an angle bracket, or extra whitespace.
$rows = $dbh->query(
    'SELECT bills.id, CONCAT(sessions.year, " ", bills.number) AS label, bills.catch_line
    FROM bills
    LEFT JOIN sessions ON bills.session_id = sessions.id
    WHERE bills.catch_line REGEXP "[&<>]|[[:space:]]{2}|^[[:space:]]|[[:space:]]$"
    ORDER BY bills.id'
)->fetchAll(PDO::FETCH_ASSOC);

$update = $dbh->prepare('UPDATE bills SET catch_line = :catch_line WHERE id = :id');
$changed = [];
foreach ($rows as $row) {
    $plain = fullyPlain($row['catch_line']);
    if ($plain === $row['catch_line']) {
        continue;
    }
    echo ($apply ? 'Fixing ' : 'Would fix ') . $row['label'] . ': ' . $row['catch_line'] . "\n"
        . '    → ' . $plain . "\n";
    $changed[] = (int) $row['id'];
    if ($apply) {
        $update->execute([':catch_line' => $plain, ':id' => $row['id']]);
    }
}

if ($apply) {
    BillCache::forget($mc, $changed);
}

echo count($changed) . ' catch lines ' . ($apply ? 'fixed.' : 'would be fixed. Run with --apply to fix them.') . "\n";
