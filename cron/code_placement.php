<?php

/*
 * Place each section that the session's bills name in the structure of the Code of Virginia
 * (bills_section_numbers.structure_token), where it isn't yet, or where the Code has changed
 * since: when code_structure is reloaded, or once a section a bill added is in the Code. The rules
 * are in RsMachine\CodePlacement. code_sections places sections as it stores them; this catches
 * the rest.
 *
 * To place a past session's sections, run it with --session (php cron/run.php --session=32
 * code_placement).
 */

use RsMachine\CodePlacement;
use RsMachine\TaskResult;

$counts = CodePlacement::update($dbh, SESSION_ID);

if ($counts['placed'] === 0) {
    return TaskResult::skipped('no section needed placing that could be placed ('
        . $counts['unplaced'] . ' can\'t be)');
}

$log->put('Placed ' . $counts['placed'] . ' sections of bills in the Code\'s structure; '
    . $counts['unplaced'] . ' couldn\'t be.', 2);

return TaskResult::completed($counts);
