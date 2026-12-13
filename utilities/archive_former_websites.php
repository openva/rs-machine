<?php

/*
 * Point former legislators' websites (terms.url) at the Wayback Machine's copy of each site from
 * before their term ended (see RsMachine\FormerWebsites).
 *
 * cron/tasks/check_websites.php converts terms as they end, a few each month. This converts the
 * ones that ended before it existed (about 180, taking 40 minutes or so, since requests to the
 * Wayback Machine are spaced 5 seconds apart). If the Wayback Machine stops answering, it stops;
 * run it again later to pick up where it left off. It's safe to rerun: a term already pointed at
 * the Wayback Machine is skipped, and one with no good capture is tried again.
 *
 * Usage: php utilities/archive_former_websites.php [--apply] [--limit=N]
 *
 * Without --apply, it lists the changes it would make, and makes none.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

use RsMachine\FormerWebsites;

$arguments = array_slice($argv, 1);
$apply = in_array('--apply', $arguments, true);
$limit = null;
foreach ($arguments as $argument) {
    if (preg_match('/^--limit=(\d+)$/', $argument, $matches)) {
        $limit = (int) $matches[1];
    }
}

$dbh = new Database()->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$mc = null;
if (class_exists('Memcached') && defined('MEMCACHED_SERVER')) {
    $mc = new Memcached();
    $mc->addServer(MEMCACHED_SERVER, defined('MEMCACHED_PORT') ? MEMCACHED_PORT : 11211);
}

$today = new DateTimeImmutable('today');
$terms = count(FormerWebsites::terms($dbh, $today, $limit));
echo $terms . " ended terms' websites aren't Wayback Machine links yet.\n\n";

['results' => $results, 'stopped' => $stopped] = new FormerWebsites()->archive($dbh, $mc, $today, $apply, $limit);

$found = 0;
foreach ($results as $result) {
    echo 'term ' . $result['term_id'] . ': ' . $result['url'] . ' → '
        . ($result['capture'] ?? 'no good capture, so left alone') . "\n";
    if ($result['capture'] !== null) {
        $found++;
    }
}

echo "\n" . ($apply ? 'Changed ' : 'Would change ') . $found . ' terms, and '
    . (count($results) - $found) . " had no good capture.\n";
if ($stopped !== null) {
    echo 'Stopped early, with ' . ($terms - count($results)) . ' terms to go: ' . $stopped
        . ". Run this again later to continue.\n";
}

if (!$apply) {
    echo "Nothing was changed. Run with --apply to make these changes.\n";
}
