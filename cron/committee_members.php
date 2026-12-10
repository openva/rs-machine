<?php

/*
 * Bring committee and subcommittee memberships up to date with LIS: add new members, and end the
 * memberships of anybody LIS no longer lists as a member.
 */

include_once(__DIR__ . '/../includes/settings.inc.php');
include_once(__DIR__ . '/../includes/functions.inc.php');
include_once(__DIR__ . '/../includes/vendor/autoload.php');

/*
 * Connect to the database
 */
$database = new Database();
$db = $database->connect();
$GLOBALS['dbh'] = $db;

/*
 * Instantiate the logging class
 */
$log = new Log();

/*
 * Prepare session code for API calls
 */
$session_code = '20' . SESSION_LIS_ID;

/*
 * The LIS API numbers sessions differently than we do, and returns rosters from long-past sessions
 * if given our session ID.
 */
if (!defined('SESSION_LIS_API_ID') || SESSION_LIS_API_ID === '') {
    $log->put('Error: SESSION_LIS_API_ID is not defined, so committee members can\'t be fetched.', 8);
    return \RsMachine\TaskResult::failed('SESSION_LIS_API_ID is not defined.');
}

/*
 * Step 1: Fetch all committees from the Committee API to get the CommitteeID mapping
 */
$log->put('Fetching committee list from Committee API...', 3);

$api_committees = [];
foreach (['H', 'S'] as $chamber_code) {
    $url = 'https://lis.virginia.gov/Committee/api/getcommitteelistasync';
    $query_params = [
        'sessionID' => SESSION_LIS_API_ID,
        'chamberCode' => $chamber_code,
        'includeSubCommittees' => 'true'
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url . '?' . http_build_query($query_params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'WebAPIKey: ' . LIS_KEY,
        'Accept: application/json'
    ]);

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    if ($response === false || $http_code >= 400) {
        $log->put('Error: Committee API request failed for chamber ' . $chamber_code . ' with HTTP ' . $http_code . ': ' . $error, 8);
        return \RsMachine\TaskResult::failed('Could not fetch committee list from API.');
    }

    if ($http_code == 204) {
        $log->put('No committees found for chamber ' . $chamber_code, 4);
        continue;
    }

    $data = json_decode($response, true);

    if ($data === null || !isset($data['Success'])) {
        $log->put('Error: Invalid JSON response from Committee API for chamber ' . $chamber_code, 8);
        return \RsMachine\TaskResult::failed('Invalid response from Committee API.');
    }

    if ($data['Success'] !== true) {
        $log->put('Error: Committee API reported failure for chamber ' . $chamber_code . ': ' . ($data['FailureMessage'] ?? 'Unknown error'), 8);
        return \RsMachine\TaskResult::failed('Committee API reported failure.');
    }

    if (!empty($data['Committees'])) {
        foreach ($data['Committees'] as $committee) {
            // Store mapping of CommitteeNumber to CommitteeID
            if (!empty($committee['CommitteeNumber']) && isset($committee['CommitteeID'])) {
                $api_committees[$committee['CommitteeNumber']] = $committee['CommitteeID'];
            }
        }
    }
}

$log->put('Retrieved ' . count($api_committees) . ' committees from API.', 3);

if (count($api_committees) < 20) {
    $log->put('Error: Too few committees retrieved from API (' . count($api_committees) . ').', 8);
    return \RsMachine\TaskResult::failed('Too few committees retrieved from API.');
}

/*
 * Step 2: The committees and subcommittees in the database that LIS numbers (the subcommittees
 * that the committees task adds; those from before 2026 have no LIS number, and have ended).
 */
$committees = $GLOBALS['dbh']->query(
    'SELECT id, lis_id, chamber, parent_id
    FROM committees
    WHERE date_ended IS NULL AND lis_id IS NOT NULL
    ORDER BY parent_id IS NOT NULL, id'
)->fetchAll(PDO::FETCH_ASSOC);

if (empty($committees)) {
    $log->put('Error: No committees found in database.', 8);
    return \RsMachine\TaskResult::failed('No committees found in database.');
}

/*
 * Map each current legislator's LIS ID to their person ID, which is what
 * committee_members.representative_id holds. (Import::create_legislator_list() returns term IDs,
 * which differ from person IDs for anybody who's taken office recently.)
 */
$legislators = [];
$stmt = $GLOBALS['dbh']->query(
    'SELECT person_id, lis_id, chamber
    FROM terms
    WHERE date_started <= CURDATE() AND (date_ended IS NULL OR date_ended >= CURDATE())
    ORDER BY date_started ASC'
);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $term) {
    $prefix = $term['chamber'] === 'house' ? 'H' : 'S';
    $legislators[$prefix . (int)$term['lis_id']] = (int)$term['person_id'];
}

if (empty($legislators)) {
    $log->put('Error: No legislators found in database.', 8);
    return \RsMachine\TaskResult::failed('No legislators found in database.');
}

/*
 * Step 3: Fetch committee members from the API for all committees
 */
$all_members = [];
$total_members = 0;

/*
 * The people that LIS lists as each committee's members, by committee ID and then person ID. Only
 * committees whose list was retrieved, and matched our legislators, appear here.
 */
$current_members = [];

foreach ($committees as $committee) {
    // The committee's number in LIS: "H02" for a committee, "H02001" for a subcommittee.
    $committee_number = \RsMachine\Committees::number(
        strtolower($committee['chamber']),
        (int) $committee['lis_id'],
        $committee['parent_id'] !== null
    );

    // Look up the API's CommitteeID for this committee
    if (!isset($api_committees[$committee_number])) {
        $log->put('Warning: Committee ' . $committee_number . ' (DB ID: ' . $committee['id'] . ') not found in API response.', 4);
        continue;
    }

    $committee_api_id = $api_committees[$committee_number];

    $log->put('Fetching members for committee ' . $committee_number . ' (API ID: ' . $committee_api_id . ', DB ID: ' . $committee['id'] . ')', 2);

    // With subcommittees, about 100 requests, so space them out (as Committees::fetch() does).
    usleep(100000);

    // Call the MembersByCommittee API endpoint
    $url = 'https://lis.virginia.gov/MembersByCommittee/api/getcommitteememberslistasync';
    $query_params = [
        'committeeID' => (int)$committee_api_id,
        'sessionCode' => (int)$session_code,
        'sessionID' => SESSION_LIS_API_ID
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url . '?' . http_build_query($query_params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'WebAPIKey: ' . LIS_KEY,
        'Accept: application/json'
    ]);

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    if ($response === false || $http_code >= 400) {
        $log->put('Error: API request failed for committee ' . $committee_number . ' with HTTP ' . $http_code . ': ' . $error, 5);
        continue;
    }

    if ($http_code == 204) {
        $log->put('No members found for committee ' . $committee_number, 3);
        continue;
    }

    $data = json_decode($response, true);

    if ($data === null || !isset($data['Success'])) {
        $log->put('Error: Invalid JSON response for committee ' . $committee_number, 5);
        continue;
    }

    if ($data['Success'] !== true) {
        $log->put('Error: API reported failure for committee ' . $committee_number . ': ' . ($data['FailureMessage'] ?? 'Unknown error'), 5);
        continue;
    }

    if (empty($data['MemberList'])) {
        $log->put('No members found for committee ' . $committee_number, 3);
        continue;
    }

    // Process each member
    foreach ($data['MemberList'] as $member_data) {
        // The API includes members who have since been removed from the committee
        if (!empty($member_data['RemoveDate']) && strtotime($member_data['RemoveDate']) <= time()) {
            continue;
        }

        if (empty($member_data['MemberNumber'])) {
            $log->put('Warning: Member found without MemberNumber for committee ' . $committee_number, 4);
            continue;
        }

        // Look up the person ID from the member number (e.g. "H0389")
        $member_number = $member_data['MemberNumber'];
        $lookup_key = $member_number[0] . (int)substr($member_number, 1);
        $representative_id = $legislators[$lookup_key] ?? false;

        if ($representative_id === false) {
            $log->put('Warning: Could not find representative for member number ' . $member_data['MemberNumber'], 4);
            continue;
        }

        // Map committee role title to position enum
        $position = null;
        if (!empty($member_data['CommitteeRoleTitle'])) {
            $role = strtolower(trim($member_data['CommitteeRoleTitle']));
            if (stripos($role, 'chair') !== false && stripos($role, 'vice') === false) {
                $position = 'chair';
            } elseif (stripos($role, 'vice') !== false && stripos($role, 'chair') !== false) {
                $position = 'vice chair';
            }
        }

        // Parse assignment date
        $date_started = SESSION_START; // Default to session start
        if (!empty($member_data['AssignDate'])) {
            $parsed_date = date('Y-m-d', strtotime($member_data['AssignDate']));
            if ($parsed_date !== false) {
                $date_started = $parsed_date;
            }
        }

        $current_members[$committee['id']][$representative_id] = true;

        $all_members[] = [
            'committee_id' => $committee['id'],
            'representative_id' => $representative_id,
            'position' => $position,
            'date_started' => $date_started,
            'member_number' => $member_data['MemberNumber'],
            'member_name' => trim($member_data['MemberDisplayName'] ?? '')
        ];

        $total_members++;
    }

    $log->put('Found ' . count($data['MemberList']) . ' members for committee ' . $committee_number, 2);
}

/*
 * Validate we have a plausible number of committee memberships
 */
if ($total_members < 300) {
    $log->put('Error: Only ' . $total_members . ' total committee memberships found, which is implausibly low.', 8);
    return \RsMachine\TaskResult::failed('only ' . $total_members . ' committee memberships were found in the API, which is implausibly low');
}

$log->put('Successfully retrieved ' . $total_members . ' total committee memberships from API.', 4);

/*
 * Store the new member list using prepared statements
 */
$inserted = 0;
$skipped = 0;

foreach ($all_members as $member) {
    // Check if this membership already exists
    $check_sql = 'SELECT id FROM committee_members
                  WHERE committee_id = :committee_id
                  AND representative_id = :representative_id
                  AND date_ended IS NULL';
    $check_stmt = $GLOBALS['dbh']->prepare($check_sql);
    $check_stmt->execute([
        ':committee_id' => $member['committee_id'],
        ':representative_id' => $member['representative_id']
    ]);

    if ($check_stmt->fetch()) {
        // Membership already exists
        $skipped++;
        continue;
    }

    // Insert new membership
    $sql = 'INSERT INTO committee_members
            SET committee_id = :committee_id,
                representative_id = :representative_id,
                position = :position,
                date_started = :date_started,
                date_created = NOW()';

    $params = [
        ':committee_id' => $member['committee_id'],
        ':representative_id' => $member['representative_id'],
        ':position' => $member['position'],
        ':date_started' => $member['date_started']
    ];

    $stmt = $GLOBALS['dbh']->prepare($sql);
    $result = $stmt->execute($params);

    if ($result) {
        $inserted++;
        $log->put('Added ' . $member['member_name'] . ' (' . $member['member_number'] . ') to committee ' . $member['committee_id'], 3);
    } else {
        $error_info = $stmt->errorInfo();
        $log->put('Failed to add member ' . $member['member_number'] . ' to committee ' . $member['committee_id'] . ': ' . $error_info[2], 5);
    }
}

/*
 * End the memberships of anybody that LIS no longer lists, on committees whose member lists we
 * retrieved. (A committee whose list couldn't be retrieved keeps its members, rather than losing
 * them all over an API error.)
 */
$ended = 0;
foreach ($current_members as $committee_id => $people) {
    $person_ids = array_keys($people);
    $placeholders = implode(',', array_fill(0, count($person_ids), '?'));
    $stmt = $GLOBALS['dbh']->prepare(
        'UPDATE committee_members
        SET date_ended = CURDATE()
        WHERE
            committee_id = ? AND
            date_ended IS NULL AND
            representative_id NOT IN (' . $placeholders . ')'
    );
    $stmt->execute(array_merge([$committee_id], $person_ids));
    $ended += $stmt->rowCount();
}

/*
 * A committee that has been disbanded or replaced has no members, so end any memberships that
 * outlived it, as of the committee's end.
 */
$ended += $GLOBALS['dbh']->exec(
    'UPDATE committee_members
    JOIN committees ON committees.id = committee_members.committee_id
    SET committee_members.date_ended = committees.date_ended
    WHERE
        committee_members.date_ended IS NULL AND
        committees.date_ended IS NOT NULL AND
        committees.date_ended <= CURDATE()'
);

$log->put('Committee member import complete: ' . $inserted . ' inserted, ' . $skipped
    . ' skipped (already exist), ' . $ended . ' ended (no longer listed).', 4);

return \RsMachine\TaskResult::completed(['added' => $inserted, 'unchanged' => $skipped, 'ended' => $ended]);
