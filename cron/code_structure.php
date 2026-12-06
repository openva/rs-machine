<?php

/*
 * Load the structure of the Code of Virginia, and which sections cite which, from vacode.org's bulk
 * download into code_structure, code_sections and code_references. The rules are in
 * RsMachine\CodeStructure.
 *
 * The download's hash is kept in cron/hashes/code-structure.md5, so the tables are replaced only
 * when it changes (or when they're empty).
 */

use RsMachine\CodeStructure;
use RsMachine\TaskResult;

$hash_path = __DIR__ . '/hashes/code-structure.md5';
$zip_path = tempnam(sys_get_temp_dir(), 'code-json-');

try {
    // A refused download (by Cloudflare, say) fails the task, which logs why, and to Slack. The
    // tables are left as they are.
    try {
        CodeStructure::download($zip_path);
    } catch (RuntimeException $e) {
        return TaskResult::failed($e->getMessage());
    }

    $hash = md5_file($zip_path);
    $loaded = (int) $dbh->query('SELECT COUNT(*) FROM code_sections')->fetchColumn();
    if ($loaded > 0 && is_readable($hash_path) && trim((string) file_get_contents($hash_path)) === $hash) {
        return TaskResult::skipped('vacode.org\'s download hasn\'t changed');
    }

    $code = CodeStructure::read($zip_path);
    if (count($code['sections']) < CodeStructure::MINIMUM_SECTIONS) {
        return TaskResult::failed('vacode.org\'s download has only ' . count($code['sections'])
            . ' sections, so it wasn\'t loaded');
    }

    $counts = CodeStructure::replace($dbh, $code);
} finally {
    @unlink($zip_path);
}

if (!is_dir(dirname($hash_path))) {
    mkdir(dirname($hash_path), 0755, true);
}
if (file_put_contents($hash_path, $hash) === false) {
    $log->put('Unable to write ' . $hash_path, 5);
}

$log->put('Loaded the Code of Virginia\'s structure from vacode.org: ' . $counts['sections'] . ' sections, '
    . $counts['units'] . ' units, and ' . $counts['references'] . ' citations.', 3);

return TaskResult::completed($counts);
