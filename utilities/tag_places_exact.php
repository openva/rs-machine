<?php

/*
 * Tag past sessions' bills with the counties and cities that they name plainly, without GPT.
 *
 * cron/update_places.php checks only bills from RsMachine\PlaceNames::FIRST_YEAR on. This checks
 * a session's unchecked bills by exact matching alone (see PlaceTagger::exactMatchSession()). A
 * bill that names places only plainly ("Fairfax County," "City of Norfolk") is tagged and recorded
 * as checked. One that names places in other ways ("the Counties of Henrico and Chesterfield,"
 * towns) is tagged with what exact matching found, and left unchecked, for GPT, if it's ever
 * asked. It's safe to rerun.
 *
 * Without --apply, it only reports what it would do.
 *
 * Usage: php utilities/tag_places_exact.php [--apply] <session ID> [<session ID> ...]
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

use RsMachine\BillCache;
use RsMachine\PlaceTagger;

$usage = "Usage: php utilities/tag_places_exact.php [--apply] <session ID> [<session ID> ...]\n";
$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$session_ids = array_map(intval(...), array_values(array_diff($args, ['--apply'])));
if ($session_ids === [] || in_array(0, $session_ids, true)) {
    fwrite(STDERR, $usage);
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

// GPT is never asked.
$tagger = new PlaceTagger($dbh, null, fn (string $text): ?array => null, fn (): bool => false);

$places = fn (int $count): string => $count . ($count === 1 ? ' place' : ' places');

foreach ($session_ids as $session_id) {
    $stats = $tagger->exactMatchSession($session_id, $apply);
    if ($apply) {
        BillCache::forget($mc, $stats['changed_ids']);
    }
    echo 'Session ' . $session_id . ': ' . $stats['bills'] . ' unchecked bills. '
        . $stats['settled'] . ' name places only plainly, ' . ($apply ? 'tagged' : 'to be tagged')
        . ' with ' . $places($stats['tagged']) . '; '
        . $stats['unsettled'] . ' name places in other ways, left for GPT, with ' . $places($stats['unsettled_tagged'])
        . ' found exactly; ' . $stats['unretrieved'] . " had no text to search.\n";
}

if (!$apply) {
    echo "Nothing was changed. Run again with --apply to tag them.\n";
}
