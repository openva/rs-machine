<?php

###
# CALCULATE PARTISANSHIP
# This uses copatroning statistics in order to assign a partisanship ranking to every current
# legislator, on their current term. It's a 0-100 scale, with 0 representing left-wing and 100
# representing right-wing. See RsMachine\Partisanship for how.
###

use RsMachine\Partisanship;

if (!isset($log) || !($log instanceof Log)) {
    $log = new Log();
}

$dbh = (new Database())->connect();
if (!($dbh instanceof PDO)) {
    $log->put('partisanship: Could not connect to the database.', 5);
    return false;
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$terms = Partisanship::currentTerms($dbh);
if ($terms === []) {
    $log->put('There are no legislators in the database, which seems bad?', 10);
    return false;
}

foreach ($terms as $person_id => $term_id) {
    $score = Partisanship::forPerson($dbh, $person_id);
    if ($score !== null) {
        Partisanship::store($dbh, $term_id, $score);
    }
}
