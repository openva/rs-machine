<?php

###
# MISC. DATA EXPORT FUNCTOINS
# Dumps a bunch of data to flat files for folks to download in bulk.
###

if (!defined('SESSION_YEAR')) {
    include_once(__DIR__ . '/../includes/settings.inc.php');
    include_once(__DIR__ . '/../includes/functions.inc.php');
    include_once(__DIR__ . '/../includes/vendor/autoload.php');
}

if (!isset($log) || !($log instanceof Log)) {
    $log = new Log();
}

$downloads_dir = __DIR__ . '/../downloads/';
$downloads_dir_env = getenv('RS_JSONL_DOWNLOADS_DIR');
if ($downloads_dir_env !== false && $downloads_dir_env !== '') {
    $downloads_dir = rtrim($downloads_dir_env, "/\\") . '/';
}

/*
 * Make sure that our downloads directory exists and is writable.
 */
if (file_exists($downloads_dir) == false) {
    mkdir($downloads_dir, 0775, true);
}
if (is_writeable($downloads_dir) == false) {
    $log->put('Could not write to downloads directory', 8);
    return false;
}

// JSONL bills export settings.
// Set this to true to export JSONL for all years between $start_year and $current_year.
$export_all_years_jsonl = false;

$api_base = API_URL . '1.1';
$start_year = 2006;
$current_year = (int) date('Y');
$throttle_usec = 200000;

$api_base_env = getenv('RS_JSONL_API_BASE');
if ($api_base_env !== false && $api_base_env !== '') {
    $api_base = rtrim($api_base_env, '/');
}

$start_year_env = getenv('RS_JSONL_START_YEAR');
if ($start_year_env !== false && $start_year_env !== '') {
    $start_year = (int) $start_year_env;
}

$current_year_env = getenv('RS_JSONL_CURRENT_YEAR');
if ($current_year_env !== false && $current_year_env !== '') {
    $current_year = (int) $current_year_env;
}

$throttle_env = getenv('RS_JSONL_SLEEP_USEC');
if ($throttle_env !== false && $throttle_env !== '') {
    $throttle_usec = (int) $throttle_env;
}

function fetch_json(string $url, Log $log)
{
    if (str_starts_with($url, 'file://')) {
        $body = @file_get_contents(substr($url, 7));
        if ($body === false) {
            $log->put('Error reading ' . $url, 5);
            return false;
        }
        $decoded = json_decode($body, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            $log->put('Invalid JSON for ' . $url . ': ' . json_last_error_msg(), 5);
            return false;
        }
        return $decoded;
    }

    $curl = curl_init($url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_TIMEOUT, 30);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($curl, CURLOPT_HTTPHEADER, ['Accept: application/json']);
    curl_setopt($curl, CURLOPT_USERAGENT, 'rs-machine-jsonl-export/1.0');

    $body = curl_exec($curl);
    if ($body === false) {
        $log->put('Error fetching ' . $url . ': ' . curl_error($curl), 5);
        return false;
    }

    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($status >= 400) {
        $log->put('HTTP ' . $status . ' for ' . $url, 5);
        return false;
    }

    $decoded = json_decode($body, true);
    if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
        $log->put('Invalid JSON for ' . $url . ': ' . json_last_error_msg(), 5);
        return false;
    }

    return $decoded;
}

$db = $GLOBALS['db'] ?? null;

if ($db !== null) {

# Save a listing of the proposed changes to laws as JSON.
$sql = 'SELECT UPPER(bills.number) AS bill_number, bills.catch_line AS bill_catch_line,
		bills_section_numbers.section_number AS law
		FROM bills_section_numbers
		LEFT JOIN bills
			ON bills_section_numbers.bill_id = bills.id
		WHERE bills.session_id = ' . SESSION_ID;
$result = mysqli_query($GLOBALS['db'], $sql);

if (mysqli_num_rows($result) > 0) {
    $changes = array();
    while ($change = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
        $change['url'] = 'https://www.richmondsunlight.com/bill/' . SESSION_YEAR . '/'
            . strtolower($change['bill_number']) . '/';
        $changes[] = $change;
    }

    $changes = json_encode($changes);
    if (is_writeable($downloads_dir . 'law-changes.json')) {
        file_put_contents($downloads_dir . 'law-changes.json', $changes);
    }
}


# A list of legislators.
# (Those in office now, by their current term.)
$sql = 'SELECT terms.chamber, people.name, terms.date_started,
		terms.party, districts.number, districts.description, people.sex,
		terms.email, terms.url, terms.place,
        terms.lis_shortname, terms.lis_id,
        people.shortname, terms.sbe_id
		FROM people' . Legislator::termJoin('people.id', 'CURDATE()') . '
		LEFT JOIN districts
			ON terms.district_id=districts.id
		WHERE terms.date_started <= CURDATE() AND (terms.date_ended IS NULL OR terms.date_ended >= CURDATE())
		ORDER BY people.name COLLATE utf16_unicode_ci ASC';
$result = mysqli_query($GLOBALS['db'], $sql);
if (mysqli_num_rows($result) > 0) {
    $csv_header = array('Chamber', 'Name', 'Date Started', 'Party', 'District #',
        'District Description', 'Sex', 'E-Mail', 'Website', 'Place Name',
        'LIS ID 1', 'LIS ID 2', 'RS ID', 'SBE ID');
    # Open a handle to write a file.
    $fp = fopen($downloads_dir . 'legislators.csv', 'w');
    if ($fp === false) {
        $log->put('Could not write to ' . $downloads_dir . 'legislators.csv.', 8);
        return false;
    }
    fputcsv($fp, $csv_header, escape: '\\');

    while ($bill = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
        $bill = array_map(static function ($value) {
            return is_string($value) ? stripslashes($value) : $value;
        }, $bill);
        fputcsv($fp, $bill, escape: '\\');
    }

    # Close the file.
    fclose($fp);
}


# A list of bills.
$sql = 'SELECT sessions.year, bills.chamber, bills.number, bills.catch_line,
		people.name AS patron, summary, status, outcome, date_introduced
		FROM bills
		LEFT JOIN people
			ON bills.chief_patron_id = people.id
		LEFT JOIN sessions
			ON bills.session_id=sessions.id
		ORDER BY sessions.year ASC, bills.chamber DESC,
		SUBSTRING(bills.number FROM 1 FOR 2) ASC,
		CAST(LPAD(SUBSTRING(bills.number FROM 3), 4, "0") AS UNSIGNED) ASC';
$result = mysqli_query($GLOBALS['db'], $sql);
if (mysqli_num_rows($result) > 0) {
    $csv_header = array('Year', 'Chamber','Bill #','Catch Line','Patron','Summary','Status','Outcome',
        'Date Introduced');
    # Open a handle to write a file.
    $fp = fopen($downloads_dir . 'bills.csv', 'w');
    fputcsv($fp, $csv_header, escape: '\\');

    /*
     * The same bills as JSON, an array of objects keyed by column name, written a bill at a time,
     * since it's tens of megabytes. It's written to a temporary file in cron/, outside downloads/,
     * and moved into place, so the hourly S3 sync never copies half of it. (Until December 2026, bills.json was LIS's BILLS.CSV
     * converted by csvtojson: only the current session, with the non-ASCII characters that LIS
     * replaces with "?".)
     */
    $json_path = $downloads_dir . 'bills.json';
    $json_tmp = __DIR__ . '/bills.json.tmp';
    $json_fp = fopen($json_tmp, 'w');
    if ($json_fp === false) {
        $log->put('Could not write to ' . $json_tmp . '.', 6);
    } else {
        fwrite($json_fp, '[');
    }
    $first = true;

    while ($bill = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
        $bill = array_map(static function ($value) {
            return is_string($value) ? stripslashes($value) : $value;
        }, $bill);
        fputcsv($fp, $bill, escape: '\\');

        if ($json_fp !== false) {
            $bill['year'] = (int) $bill['year'];
            fwrite($json_fp, ($first ? "\n" : ",\n")
                . json_encode($bill, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            $first = false;
        }
    }

    # Close the files.
    fclose($fp);
    if ($json_fp !== false) {
        fwrite($json_fp, "\n]\n");
        if (fclose($json_fp) && rename($json_tmp, $json_path)) {
            $log->put('Exported bills.json.', 2);
        } else {
            $log->put('Could not finish writing ' . $json_path . '.', 6);
        }
    }
}


# A list of bills by section number: every section a bill names, whether or not it's in the
# current Code (a bill may create it, or it may since have been repealed), except for what was
# misread from a bill's text as a section number, such as "60-day". The pattern is
# SECTION_NUMBER_PATTERN, in richmondsunlight.com's functions.inc.php, which every section in the
# Code matches.
$sql = 'SELECT sessions.year, UPPER(bills.number) AS bill, bills_section_numbers.section_number
		FROM bills
		INNER JOIN bills_section_numbers
			ON bills.id = bills_section_numbers.bill_id
		LEFT JOIN sessions
			ON bills.session_id = sessions.id
		WHERE bills_section_numbers.section_number
			REGEXP "^[0-9]+([.][0-9]+[A-Z]?)?-[0-9]+([.][0-9]+)*(:[0-9]+([.][0-9]+)*)?$"
		ORDER BY year ASC,
		SUBSTRING(bills.number FROM 1 FOR 2) ASC,
		CAST(LPAD(SUBSTRING(bills.number FROM 3), 4, "0") AS unsigned) ASC';
$result = mysqli_query($GLOBALS['db'], $sql);
if (mysqli_num_rows($result) > 0) {
    $csv_header = array('Year','Bill #','Section #');
    # Open a handle to write a file.
    $fp = fopen($downloads_dir . 'sections.csv', 'w');
    fputcsv($fp, $csv_header, escape: '\\');

    while ($bill = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
        $bill = array_map(static function ($value) {
            return is_string($value) ? stripslashes($value) : $value;
        }, $bill);
        fputcsv($fp, $bill, escape: '\\');
    }

    # Close the file.
    fclose($fp);
}


/*
 * A list of committees and their members.
 */
$sql = 'SELECT CONCAT(UPPER(SUBSTRING(committees.chamber, 1, 1)), SUBSTRING(committees.chamber FROM 2), " ", committees.name) AS committee,
		terms.name_formatted AS name, people.shortname AS id,
		committee_members.position
		FROM committees
		LEFT JOIN committee_members
			ON committees.id = committee_members.committee_id
		LEFT JOIN people
			ON committee_members.representative_id = people.id'
        . Legislator::termJoin('committee_members.representative_id', 'CURDATE()', 'committees.chamber') . '
		WHERE
            committees.parent_id IS NULL AND
            committee_members.date_ended IS NULL AND
            committees.date_ended IS NULL
		ORDER BY committees.chamber ASC, committees.name ASC, position DESC';
$result = mysqli_query($GLOBALS['db'], $sql);
if (mysqli_num_rows($result) > 0) {
    $committees = array();
    while ($membership = mysqli_fetch_array($result)) {
        if (empty($membership['position'])) {
            $membership['position'] = 'member';
        }
        $committees[$membership['committee']][] = array($membership['name'], $membership['id'], $membership['position']);
    }
    $committees = json_encode($committees);
    file_put_contents($downloads_dir . 'committees.json', $committees);
}


# The full text of all bills.
$sql = 'SELECT sessions.year, bills_full_text.number, bills_full_text.text
		FROM bills_full_text
		LEFT JOIN bills
			ON bills_full_text.bill_id = bills.id
		LEFT JOIN sessions
			ON bills.session_id = sessions.id
		WHERE bills_full_text.text IS NOT NULL AND bills.number IS NOT NULL
		AND bills.session_id = ' . SESSION_ID . '
		ORDER BY sessions.year ASC, bills_full_text.number ASC';
$result = mysqli_query($GLOBALS['db'], $sql);

if (mysqli_num_rows($result) > 0) {
    if (file_exists($downloads_dir . 'bills/') === false) {
        $success = mkdir($downloads_dir . 'bills/');
        if ($success === false) {
            $log->put('Could not create ' . $downloads_dir . 'bills/ directory', 7);
        }
    }

    # Rather than check each time if the year's directory exists, just keep track here.
    $exists = array();

    while ($bill = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
        $bill = array_map(static function ($value) {
            return is_string($value) ? stripslashes($value) : $value;
        }, $bill);

        # Neaten up the bill text.
        $bill['text'] = preg_replace("/\n\s+/", "\n", $bill['text']);
        $bill['text'] = preg_replace("/\s\n/", " ", $bill['text']);
        $bill['text'] = str_replace(' </p>', '</p>', $bill['text']);
        $bill['text'] = str_replace('<p> ', '<p>', $bill['text']);
        $bill['text'] = str_replace('  ', ' ', $bill['text']);
        $bill['text'] = str_replace("</p>\n<p>", "</p>\n\n<p>", $bill['text']);

        # Convert the bill number to lowercase.
        $bill['number'] = strtolower($bill['number']);

        # If we're encountering this year for the first time in this process, then check if the
        # directory already exists. If it doesn't exist, create it.
        if (!in_array($bill['year'], $exists)) {
            if (file_exists($downloads_dir . 'bills/' . $bill['year']) === false) {
                $success = mkdir($downloads_dir . 'bills/' . $bill['year']);
                if ($success === false) {
                    $log->put('Could not create directory ' . $downloads_dir . 'bills/' . $bill['year'], 8);
                    return false;
                }
            }

            # Make a note that this year's directory already exists.
            $exists[] = $bill['year'];
        }

        # If the file doesn't already exist, save it.
        if (file_exists($downloads_dir . 'bills/' . $bill['year'] . '/' . $bill['number'] . '.html') === false) {
            file_put_contents($downloads_dir . 'bills/' . $bill['year'] . '/' . $bill['number'] . '.html', $bill['text']);
        }
    }
}



# Video clips.
$filename = $downloads_dir . 'video-index.json';
if (is_writeable($filename)) {
    # There's too much data to hold in a single array, so we output our JSON piecemeal. Start things
    # off by writing an opening bracket.
    file_put_contents($filename, '[');

    # Get a listing of every clip.
    $sql = 'SELECT files.path, files.date, files.chamber, video_clips.time_start, video_clips.time_end,
				people.shortname AS legislator, UPPER(bills.number) AS bill
			FROM video_clips
			LEFT JOIN files
				ON video_clips.file_id = files.id
			LEFT JOIN people
				ON video_clips.legislator_id = people.id
			LEFT JOIN bills
				ON video_clips.bill_id = bills.id
			ORDER BY files.date ASC, files.chamber ASC, video_clips.time_start ASC';
    $result = mysqli_query($GLOBALS['db'], $sql);
    if (mysqli_num_rows($result) > 0) {
        $clips = array();
        while ($clip = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
            if (substr($clip['path'], 0, 1) == '/') {
                $clip['path'] = 'https://www.richmondsunlight.com' . $clip['path'];
            }
            # Write this clip, as JSON, to our file.
            file_put_contents($downloads_dir . 'video-index.json', json_encode($clip) . ',', FILE_APPEND);
        }
    }

    # Wrap up by hacking off the last character (an extraneous comma) and adding a closing bracket.
    $fp = fopen($filename, 'r+');
    ftruncate($fp, filesize($filename) - 1);
    fseek($fp, 0, SEEK_END);
    fwrite($fp, ']');
    fclose($fp);
}

} // end if ($db !== null)

# JSONL exports for bills (per year).
$years = $export_all_years_jsonl ? range($start_year, $current_year) : array($current_year);
foreach ($years as $year) {
    $output_path = $downloads_dir . 'bills-' . $year . '.jsonl';
    $temp_path = $output_path . '.tmp';

    $list_url = $api_base . '/bills/' . $year . '.json';
    $bill_list = fetch_json($list_url, $log);
    if ($bill_list === false || !is_array($bill_list)) {
        $log->put('Could not load bill list for ' . $year . '.', 5);
        continue;
    }

    $fp = fopen($temp_path, 'w');
    if ($fp === false) {
        $log->put('Could not write JSONL temp file for ' . $year . '.', 8);
        continue;
    }

    $count = 0;
    $errors = 0;

    foreach ($bill_list as $bill_summary) {
        if (!isset($bill_summary['number'])) {
            $errors++;
            continue;
        }

        $bill_id = $bill_summary['number'];
        $bill_url = $api_base . '/bill/' . $year . '/' . rawurlencode($bill_id) . '.json';
        $bill_detail = fetch_json($bill_url, $log);
        if ($bill_detail === false) {
            $errors++;
            continue;
        }

        $line = json_encode($bill_detail, JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            $errors++;
            continue;
        }

        fwrite($fp, $line . "\n");
        $count++;

        if ($throttle_usec > 0) {
            usleep($throttle_usec);
        }
    }

    fclose($fp);

    if (!rename($temp_path, $output_path)) {
        $log->put('Could not finalize JSONL export for ' . $year . '.', 5);
        unlink($temp_path);
        continue;
    }

    $log->put('Exported ' . $count . ' bills for ' . $year . ' with ' . $errors . ' errors.', 2);
}
