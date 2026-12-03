<?php

/*
 * Add legislators' earlier terms to terms, from LIS's lists of the members of each of our
 * sessions, and correct the dates of existing terms that those show to be wrong. (See
 * src/EarlierTerms.php for how.)
 *
 * terms has, for many legislators, only their latest term: a senator's years in the House are
 * often missing, so their House bills, copatronages, and votes are shown as a senator's. Nothing
 * from before our earliest session is fetched.
 *
 * By default, this only reports what it would do. Run it with --apply to do it.
 *
 * Usage: php utilities/backfill_terms.php [--apply] [--save <dir>] [--from <dir>]
 *   --apply  Add the terms and make the corrections (all or none of them).
 *   --save   Save LIS's lists to this directory, as <session code>.json.
 *   --from   Read LIS's lists from this directory, rather than from LIS.
 */

use RsMachine\EarlierTerms;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

$arguments = array_slice($argv, 1);
$apply = false;
$save = null;
$from = null;
while ($arguments !== []) {
    $argument = array_shift($arguments);
    if ($argument === '--apply') {
        $apply = true;
    } elseif ($argument === '--save') {
        $save = array_shift($arguments);
    } elseif ($argument === '--from') {
        $from = array_shift($arguments);
    } else {
        fwrite(STDERR, "Usage: php utilities/backfill_terms.php [--apply] [--save <dir>] [--from <dir>]\n");
        exit(1);
    }
}
if (($from !== null && !is_dir($from)) || ($save !== null && !is_dir($save))) {
    fwrite(STDERR, "No such directory: " . ($from ?? $save) . "\n");
    exit(1);
}
if ($from === null && (!defined('LIS_KEY') || LIS_KEY === '')) {
    fwrite(STDERR, "LIS_KEY isn't set, so LIS's lists can't be fetched (or use --from).\n");
    exit(1);
}

$dbh = (new Database())->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$dbh->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$sessions = $dbh->query('SELECT id, year, suffix, lis_id, date_started, date_ended FROM sessions
    WHERE lis_id IS NOT NULL ORDER BY date_started')->fetchAll();
$people = $dbh->query('SELECT id, shortname, name, name_formal FROM people')->fetchAll();
$terms = $dbh->query('SELECT id, person_id, name_formatted, lis_shortname, lis_id, chamber, party,
    district_id, date_started, date_ended, place FROM terms')->fetchAll();
$districts = $dbh->query('SELECT id, chamber, number, date_started, date_ended FROM districts')->fetchAll();

/*
 * LIS's list of each session's members.
 */
$rosters = [];
foreach ($sessions as $session) {
    $code = '20' . $session['lis_id'];
    if ($from !== null) {
        $file = rtrim($from, '/') . '/' . $code . '.json';
        $response = is_readable($file) ? file_get_contents($file) : false;
    } else {
        $ch = curl_init('https://lis.virginia.gov/Member/api/getactivemembersasync?sessionCode=' . $code);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['WebAPIKey: ' . LIS_KEY, 'Accept: application/json'],
        ]);
        $response = curl_exec($ch);
        if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
            $response = false;
        }
        curl_close($ch);
    }
    $data = $response === false ? null : json_decode($response, true);
    if (!is_array($data) || !isset($data['Members']) || !is_array($data['Members'])) {
        // A session that's missing would leave gaps in people's terms, so stop.
        fwrite(STDERR, 'Could not get the members of session ' . $code . " from LIS. Nothing was changed.\n");
        exit(1);
    }
    if ($save !== null) {
        file_put_contents(rtrim($save, '/') . '/' . $code . '.json', $response);
    }
    $rosters[$code] = $data['Members'];
}

$plan = EarlierTerms::plan($sessions, $rosters, $people, $terms, $districts);

/*
 * Report it.
 */
$shortnames = array_column($people, 'shortname', 'id');
$numbers = array_column($districts, 'number', 'id');

echo count($rosters) . " sessions' members from LIS: " . count($plan['unmatched'])
    . " member records matched nobody, and the rest were matched by ";
$ways = [];
foreach ($plan['matched'] as $way => $count) {
    $ways[] = $count . ' ' . $way;
}
echo implode(', ', $ways) . ".\n\n";

echo count($plan['add']) . ' terms to add, for ' . count(array_unique(array_column($plan['add'], 'person_id')))
    . " people:\n";
foreach ($plan['add'] as $term) {
    printf(
        "  %-18s %s %-6s %s-%-3s %s to %-10s  %s  (matched by %s)\n",
        $shortnames[$term['person_id']] ?? $term['person_id'],
        $term['member'],
        $term['chamber'],
        $term['party'],
        $numbers[$term['district_id']] ?? '?',
        $term['date_started'],
        $term['date_ended'] ?? 'now',
        $term['name_formatted'],
        $term['how']
    );
}

echo "\n" . count($plan['correct']) . " existing terms' dates to correct:\n";
foreach ($plan['correct'] as $change) {
    printf(
        "  %-18s term %-5d %-12s %s to %s\n",
        $shortnames[$change['person_id']] ?? $change['person_id'],
        $change['term_id'],
        $change['field'],
        $change['from'] ?? 'empty',
        $change['to'] ?? 'empty'
    );
}

if ($plan['unmatched'] !== []) {
    echo "\nMember records that match nobody in people (their terms aren't added):\n";
    foreach ($plan['unmatched'] as $member) {
        echo '  ' . $member['MemberNumber'] . ' ' . ($member['ListDisplayName'] ?? '') . "\n";
    }
}
if ($plan['problems'] !== []) {
    echo "\nProblems:\n";
    foreach ($plan['problems'] as $problem) {
        echo '  ' . $problem . "\n";
    }
}

if (!$apply) {
    echo "\nNothing was changed. Run this with --apply to make these changes.\n";
    exit(0);
}

try {
    $done = EarlierTerms::apply($dbh, $plan);
} catch (RuntimeException $e) {
    fwrite(STDERR, "\n" . $e->getMessage() . "\n");
    exit(1);
}
echo "\nAdded " . $done['added'] . ' terms, and corrected ' . $done['corrected'] . " existing terms' dates.\n";
