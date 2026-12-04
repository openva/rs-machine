<?php

/*
 * Score one legislator's partisanship, and store it on their latest term, whether or not they're
 * serving now. (cron/partisanship.php scores only current legislators, daily.) For a legislator who
 * has left office, whose copatronages won't change, this gives the score they left with.
 *
 * Until December 2026, cron/partisanship.php stored each score on the term whose ID was the
 * person's ID, which was sometimes a former legislator's latest term: Nick Freitas's (njfreitas)
 * was given Mike Franklin's score. This puts such a score right.
 *
 * Usage: php utilities/score_partisanship.php <shortname> [--apply]
 *
 * Without --apply, it says what it would store, and stores nothing.
 */

use RsMachine\Partisanship;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

$arguments = array_slice($argv, 1);
$apply = in_array('--apply', $arguments, true);
$shortnames = array_values(array_diff($arguments, ['--apply']));
if (count($shortnames) !== 1) {
    fwrite(STDERR, "Usage: php utilities/score_partisanship.php <shortname> [--apply]\n");
    exit(1);
}

$dbh = (new Database())->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stmt = $dbh->prepare('SELECT id FROM people WHERE shortname = ?');
$stmt->execute([$shortnames[0]]);
$person_id = $stmt->fetchColumn();
$term_id = $person_id === false ? null : Partisanship::latestTerm($dbh, (int) $person_id);
if ($term_id === null) {
    fwrite(STDERR, 'Nobody with the shortname ' . $shortnames[0] . " has a term.\n");
    exit(1);
}

$stmt = $dbh->prepare('SELECT partisanship FROM terms WHERE id = ?');
$stmt->execute([$term_id]);
$was = $stmt->fetchColumn();

$score = Partisanship::forPerson($dbh, (int) $person_id);
if ($score === null) {
    echo $shortnames[0] . " has no copatronages to score. Nothing was changed.\n";
    exit(0);
}

echo $shortnames[0] . "'s latest term (" . $term_id . '): ' . $was . ' → ' . $score . ".\n";
if (!$apply) {
    echo "Nothing was changed. Run this with --apply to store it.\n";
    exit(0);
}
Partisanship::store($dbh, $term_id, $score);
echo "Stored.\n";
