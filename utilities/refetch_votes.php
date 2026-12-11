<?php

/*
 * Store again how each legislator voted in a session's votes, from LIS.
 *
 * Until November 2026, representatives.id held the ID of a person's first term, not the person's
 * ID, for anyone who took office after people and terms were created. vote.php recorded votes by
 * representatives.id, so those legislators' votes were stored under term IDs, some of which are
 * other legislators' person IDs. Where two legislators in a vote shared an ID, one's vote
 * overwrote the other's. This replaces each vote's legislators' votes with LIS's, by person ID.
 *
 * It also corrects each vote's tally, total, and outcome (see RsMachine\VoteTally). Until December
 * 2026, vote.php left those not voting out of tallies (unlike the tallies from 2024 and before),
 * took the yeas and nays from its list of members rather than LIS's tally, and decided outcomes by
 * whether the yeas outnumbered the nays, so voice votes were recorded as having failed 0-0. It
 * recorded voice votes too, with every member not voting; those are removed.
 *
 * A vote any of whose voters can't be identified has its tally corrected, but its legislators'
 * votes are left alone, and reported.
 *
 * Usage: php utilities/refetch_votes.php <session ID> [--dry-run] [--from-file <LIS response>]
 *   --dry-run    Report what would change, without changing it.
 *   --from-file  Read LIS's list of the session's votes (GetVoteByIdAsync) from a file.
 */

use RsMachine\SessionMembers;
use RsMachine\VoteContention;
use RsMachine\VoteTally;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../includes/settings.inc.php';
require_once __DIR__ . '/../includes/functions.inc.php';
require_once __DIR__ . '/../includes/vendor/autoload.php';

$arguments = array_slice($argv, 1);
$dry_run = false;
$from_file = null;
$session_id = 0;
while ($arguments !== []) {
    $argument = array_shift($arguments);
    if ($argument === '--dry-run') {
        $dry_run = true;
    } elseif ($argument === '--from-file') {
        $from_file = array_shift($arguments);
    } else {
        $session_id = (int) $argument;
    }
}
if ($session_id === 0 || ($from_file !== null && !is_readable($from_file))) {
    fwrite(STDERR, "Usage: php utilities/refetch_votes.php <session ID> [--dry-run] [--from-file <file>]\n");
    exit(1);
}

$dbh = new Database()->connect();
if (!$dbh instanceof PDO) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}
$dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/*
 * LIS's list of the session's votes, with each legislator's vote.
 */
if ($from_file !== null) {
    $response = file_get_contents($from_file);
} else {
    $session = $dbh->prepare('SELECT lis_id FROM sessions WHERE id = :id');
    $session->execute([':id' => $session_id]);
    $lis_id = $session->fetchColumn();
    if (!$lis_id) {
        fwrite(STDERR, 'Session ' . $session_id . " has no LIS ID.\n");
        exit(1);
    }

    $ch = curl_init('https://lis.virginia.gov/Vote/api/GetVoteByIdAsync?sessionCode=20' . $lis_id);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['WebAPIKey: ' . LIS_KEY, 'Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
    curl_setopt($ch, CURLOPT_TIMEOUT, 300);
    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($response === false || $status !== 200) {
        fwrite(STDERR, 'Could not retrieve the votes from LIS (HTTP ' . $status . ").\n");
        exit(1);
    }
}
$lis_votes = json_decode((string) $response, true)['Votes'] ?? null;
if (!is_array($lis_votes) || $lis_votes === []) {
    fwrite(STDERR, "LIS returned no votes.\n");
    exit(1);
}

/*
 * Our record of the session's votes, and who served during it.
 */
$stmt = $dbh->prepare('SELECT lis_id, id, tally, total, outcome FROM votes WHERE session_id = :session_id');
$stmt->execute([':session_id' => $session_id]);
$our_votes = $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);

$members = SessionMembers::lookUp($dbh, $session_id);

$stored = $dbh->prepare('SELECT representative_id, vote FROM representatives_votes WHERE vote_id = :vote_id');
$delete = $dbh->prepare('DELETE FROM representatives_votes WHERE vote_id = :vote_id');
$insert = $dbh->prepare('INSERT INTO representatives_votes (representative_id, vote, vote_id, date_created)
    VALUES (:representative_id, :vote, :vote_id, NOW())');
$update_vote = $dbh->prepare('UPDATE votes SET tally = :tally, total = :total, outcome = :outcome,
    contested = :contested WHERE id = :id');
$delete_vote = $dbh->prepare('DELETE FROM votes WHERE id = :id');

$counts = ['unchanged' => 0, 'changed' => 0, 'unidentified' => 0, 'recounted' => 0,
    'outcomes' => 0, 'removed' => 0];
$unidentified = [];
foreach ($lis_votes as $lis_vote) {
    $our_vote = $our_votes[(string) ($lis_vote['VoteID'] ?? '')] ?? null;
    if ($our_vote === null) {
        continue;
    }
    $vote_id = (int) $our_vote['id'];

    /*
     * Voice votes and quorum calls have no tally, and vote.php no longer records them (see
     * RsMachine\VoteTally). Those it did record list every member as not voting, so they're removed.
     */
    $counted = VoteTally::fromLis($lis_vote);
    if ($counted === null) {
        $counts['removed']++;
        if (!$dry_run) {
            $dbh->beginTransaction();
            try {
                $delete->execute([':vote_id' => $vote_id]);
                $delete_vote->execute([':id' => $vote_id]);
                $dbh->commit();
            } catch (Throwable $e) {
                $dbh->rollBack();
                throw $e;
            }
        }
        continue;
    }

    /*
     * The vote's tally, total, and outcome. Its score (how contested it was) is recalculated
     * with its tally.
     */
    if (
        $counted['tally'] !== (string) $our_vote['tally']
        || $counted['total'] !== (int) $our_vote['total']
        || $counted['outcome'] !== (string) $our_vote['outcome']
    ) {
        $counts['recounted']++;
        if ($counted['outcome'] !== (string) $our_vote['outcome']) {
            $counts['outcomes']++;
        }
        if (!$dry_run) {
            $contested = VoteContention::score($counted['tally']);
            $update_vote->execute([
                ':tally' => $counted['tally'],
                ':total' => $counted['total'],
                ':outcome' => $counted['outcome'],
                ':contested' => $contested === null ? null : sprintf('%.2F', $contested),
                ':id' => $vote_id,
            ]);
        }
    }

    if (empty($lis_vote['VoteMember'])) {
        continue;
    }
    $chamber = ($lis_vote['ChamberCode'] ?? '') === 'S' ? 'senate' : 'house';

    // How each legislator voted, by person ID. (LIS lists some members who didn't vote, without
    // a response; there's nothing to record for them.)
    $votes = [];
    $complete = true;
    foreach ($lis_vote['VoteMember'] as $member) {
        if (!isset($member['ResponseCode']) || $member['ResponseCode'] === '') {
            continue;
        }
        $member_id = SessionMembers::memberId($chamber, (int) preg_replace('/\D/', '', (string) $member['MemberNumber']));
        if (!isset($members[$member_id])) {
            $unidentified[$member_id] = true;
            $complete = false;
            continue;
        }
        $votes[$members[$member_id]] = (string) $member['ResponseCode'];
    }
    if (!$complete) {
        $counts['unidentified']++;
        continue;
    }

    $stored->execute([':vote_id' => $vote_id]);
    $previous = array_map(strval(...), $stored->fetchAll(PDO::FETCH_KEY_PAIR));
    ksort($previous);
    ksort($votes);
    if ($previous === $votes) {
        $counts['unchanged']++;
        continue;
    }

    $counts['changed']++;
    if ($dry_run) {
        continue;
    }
    $dbh->beginTransaction();
    try {
        $delete->execute([':vote_id' => $vote_id]);
        foreach ($votes as $person_id => $response_code) {
            $insert->execute([':representative_id' => $person_id, ':vote' => $response_code, ':vote_id' => $vote_id]);
        }
        $dbh->commit();
    } catch (Throwable $e) {
        $dbh->rollBack();
        throw $e;
    }
}

$would = $dry_run ? ' would be' : '';
echo 'Session ' . $session_id . ': ' . count($lis_votes) . ' votes from LIS, ' . count($our_votes)
    . " of ours.\n"
    . '  Tallies: ' . $counts['recounted'] . $would . ' corrected (' . $counts['outcomes']
    . ' of them outcomes); ' . $counts['removed'] . ' voice votes and quorum calls' . $would
    . " removed.\n"
    . '  Legislators\' votes: ' . $counts['unchanged'] . ' votes already right, ' . $counts['changed']
    . $would . ' corrected, ' . $counts['unidentified']
    . " left alone because a voter couldn't be identified.\n";
if ($unidentified !== []) {
    echo 'Member IDs that match no one who served this session: '
        . implode(', ', array_keys($unidentified)) . "\n";
}
