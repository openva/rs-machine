<?php

/*
 * Translate the bill history of past sessions into statuses, and update their bills' statuses and
 * outcomes, clearing their cached records.
 *
 * cleanup.php does this hourly, but only for the current session, so a session whose history was
 * imported under older translation rules keeps the statuses those rules gave it. This brings it up
 * to date with RsMachine\StatusTranslation. Only untranslated history entries are translated,
 * apart from committee failures that were motions that failed, whose translations are cleared, so
 * it's safe to rerun. Outcomes are set where a status says a bill passed or failed (including, once
 * a session has adjourned, a bill still at "introduced"), but not cleared (see
 * StatusTranslation::setOutcomes()).
 *
 * Usage: php utilities/translate_statuses.php <session ID> [<session ID> ...]
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

$session_ids = array_map(intval(...), array_slice($argv, 1));
if ($session_ids === [] || in_array(0, $session_ids, true)) {
    fwrite(STDERR, "Usage: php utilities/translate_statuses.php <session ID> [<session ID> ...]\n");
    exit(1);
}

$dbh = new Database()->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$mc = null;
if (class_exists('Memcached') && defined('MEMCACHED_SERVER') && MEMCACHED_SERVER !== '') {
    $mc = new Memcached();
    $mc->addServer(MEMCACHED_SERVER, defined('MEMCACHED_PORT') ? MEMCACHED_PORT : 11211);
}

foreach ($session_ids as $session_id) {
    $before = \RsMachine\BillCache::fingerprints($dbh, $session_id);
    $translated = \RsMachine\StatusTranslation::apply($dbh, $session_id);
    $outcomes = \RsMachine\StatusTranslation::setOutcomes($dbh, $session_id, false);
    $changed = \RsMachine\BillCache::changed($before, \RsMachine\BillCache::fingerprints($dbh, $session_id));
    \RsMachine\BillCache::forget($mc, $changed);
    echo 'Session ' . $session_id . ': changed the translations of ' . $translated . ' history entries, '
        . 'the outcomes of ' . $outcomes . ' bills, and ' . count($changed) . " bills in all.\n";
}
