<?php

/*
 * Recalculate how contested every vote was (votes.contested), with RsMachine\VoteContention.
 *
 * cleanup.php scores each vote once, when it's stored, and until December 2026 it gave every vote
 * whose tally had no abstentions ("10-3") a score of 0, so those scores are wrong. This corrects
 * every stored score that differs from what VoteContention gives. Without --apply, it only reports
 * how many it would change. It's safe to rerun.
 *
 * Usage: php utilities/rescore_votes.php [--apply]
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

$apply = in_array('--apply', array_slice($argv, 1), true);

$dbh = new Database()->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$votes = $dbh->query('SELECT id, tally, contested FROM votes WHERE contested IS NOT NULL')
    ->fetchAll(PDO::FETCH_ASSOC);

$changes = [];
$unscorable = 0;
foreach ($votes as $vote) {
    $contested = \RsMachine\VoteContention::score((string) $vote['tally']);
    if ($contested === null) {
        $unscorable++;
        continue;
    }
    // Scores are stored with two decimal places, so they're compared that way.
    if (sprintf('%.2F', $contested) !== sprintf('%.2F', (float) $vote['contested'])) {
        $changes[(int) $vote['id']] = $contested;
    }
}

echo count($votes) . ' votes have scores, of which ' . count($changes) . ' are wrong'
    . ($unscorable > 0 ? ', and ' . $unscorable . ' have tallies that can\'t be scored' : '') . ".\n";

if (!$apply) {
    if ($changes !== []) {
        echo "Run with --apply to correct them.\n";
    }
    exit(0);
}

$update = $dbh->prepare('UPDATE votes SET contested = :contested WHERE id = :id');
$done = 0;
foreach (array_chunk($changes, 500, true) as $chunk) {
    $dbh->beginTransaction();
    foreach ($chunk as $id => $contested) {
        $update->execute([':contested' => sprintf('%.2F', $contested), ':id' => $id]);
    }
    $dbh->commit();
    $done += count($chunk);
}

echo 'Corrected ' . $done . " scores.\n";
