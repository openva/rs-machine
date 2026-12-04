<?php

/*
 * Score legislators' past terms. cron/partisanship.php scores only current terms, daily; this
 * scores every other term, each as it stood on the day the term ended (from the bills introduced
 * by then), which is what the daily job would have stored on its last day. Bill pages average the
 * scores of the copatrons' terms as of each bill, so they show these.
 *
 * Until December 2026, cron/partisanship.php stored each score on the term whose ID was the
 * person's ID, which was sometimes somebody else's term, and it never scored most past terms.
 * Run this once to put them right. A term's score changes after it ends only if bills from
 * before then are added, so there's no need to run it again, except for a term that has just
 * ended (whose score the daily job has already stored, as of the day before).
 *
 * Usage: php utilities/score_partisanship.php [<shortname>] [--apply]
 *
 * With a shortname, it scores only that person's past terms. Without --apply, it says what it
 * would change, and changes nothing.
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
if (count($shortnames) > 1 || ($shortnames !== [] && str_starts_with($shortnames[0], '-'))) {
    fwrite(STDERR, "Usage: php utilities/score_partisanship.php [<shortname>] [--apply]\n");
    exit(1);
}

$dbh = (new Database())->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$person_id = null;
if ($shortnames !== []) {
    $stmt = $dbh->prepare('SELECT id FROM people WHERE shortname = ?');
    $stmt->execute([$shortnames[0]]);
    $person_id = $stmt->fetchColumn();
    if ($person_id === false) {
        fwrite(STDERR, 'Nobody has the shortname ' . $shortnames[0] . ".\n");
        exit(1);
    }
    $person_id = (int) $person_id;
}

$terms = Partisanship::pastTerms($dbh, $person_id);
if ($terms === []) {
    echo "There are no past terms to score.\n";
    exit(0);
}

$stmt = $dbh->prepare('SELECT terms.partisanship, terms.name_formatted, people.shortname
    FROM terms LEFT JOIN people ON people.id = terms.person_id
    WHERE terms.id = ?');
$changed = 0;
$unscored = 0;
foreach ($terms as $term) {
    $score = Partisanship::forPerson($dbh, $term['person_id'], $term['through']);
    if ($score === null) {
        $unscored++;
        continue;
    }
    $stmt->execute([$term['term_id']]);
    $was = $stmt->fetch(PDO::FETCH_ASSOC);
    if ((int) $was['partisanship'] === $score) {
        continue;
    }
    $changed++;
    echo $was['shortname'] . ', term ' . $term['term_id'] . ' (' . $was['name_formatted'] . ', to '
        . $term['through'] . '): ' . $was['partisanship'] . ' → ' . $score . "\n";
    if ($apply) {
        Partisanship::store($dbh, $term['term_id'], $score);
    }
}

echo count($terms) . ' past terms; ' . $changed . ' ' . ($apply ? 'changed' : 'would change')
    . '; ' . $unscored . " with nothing to score (left as they are).\n";
if (!$apply && $changed > 0) {
    echo "Nothing was changed. Run this with --apply to store them.\n";
}
