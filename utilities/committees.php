<?php

/*
 * Make the committees table match LIS's list of the current session's committees and
 * subcommittees, as the committees task does daily during the legislative season (see
 * cron/tasks/committees.php and RsMachine\Committees), but at any time of year.
 *
 * The task changes nothing if LIS's list would end more than half of the open committees, in case
 * the list is incomplete. If such a change is right (a chamber has reorganized its committees),
 * apply it with --force.
 *
 * Usage: php utilities/committees.php [--force]
 */

include_once(__DIR__ . '/../includes/settings.inc.php');
include_once(__DIR__ . '/../includes/functions.inc.php');
include_once(__DIR__ . '/../includes/vendor/autoload.php');

use RsMachine\Committees;

if (!defined('SESSION_LIS_API_ID') || SESSION_LIS_API_ID === '') {
    fwrite(STDERR, "SESSION_LIS_API_ID must be set.\n");
    exit(1);
}

$force = in_array('--force', $argv, true);

$dbh = (new Database())->connect();
if (!$dbh) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}

try {
    $changes = Committees::apply(
        $dbh,
        Committees::fetch(LIS_KEY, (string) SESSION_LIS_API_ID),
        date('Y-m-d'),
        SESSION_START,
        $force
    );
} catch (RuntimeException $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}

foreach ($changes['insert'] as $committee) {
    echo 'Added ' . $committee['chamber'] . ' ' . $committee['lis_id'] . ', ' . $committee['name']
        . ', as committee ' . $committee['id'] . "\n";
}
foreach ($changes['update'] as $id => $set) {
    echo 'Updated committee ' . $id . ': ' . json_encode($set, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}
foreach ($changes['end'] as $id) {
    echo 'Ended committee ' . $id . "\n";
}
echo count($changes['insert']) . ' added, ' . count($changes['update']) . ' updated, '
    . count($changes['end']) . " ended.\n";
