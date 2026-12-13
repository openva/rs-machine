<?php

/**
 * CHECK LEGISLATORS' WEBSITES
 *
 * Looks for current legislators' websites (terms.url) that are gone for good, with the rules in
 * RsMachine\DeadWebsites, and lists them in one message to Slack, to be removed or replaced by
 * hand. It changes nothing, and keeps nothing between runs: a site that's merely down isn't
 * reported, and a gone one is reported monthly until it's dealt with.
 *
 * Former legislators' websites aren't checked, since the website doesn't show them.
 */

declare(strict_types=1);

use RsMachine\DeadWebsites;
use RsMachine\TaskContext;
use RsMachine\TaskResult;

return function (TaskContext $ctx): TaskResult {

    /** How many of the gone sites are listed in the message. */
    $listed = 25;

    $rows = $ctx->dbh->query(
        "SELECT p.shortname, t.url
        FROM terms t
        JOIN people p ON p.id = t.person_id
        WHERE
            t.url IS NOT NULL AND t.url <> '' AND
            t.date_started <= CURDATE() AND
            (t.date_ended IS NULL OR t.date_ended = '0000-00-00' OR t.date_ended >= CURDATE())
        ORDER BY p.shortname"
    )->fetchAll(PDO::FETCH_ASSOC);

    if ($rows === []) {
        return TaskResult::skipped('no current legislators have websites');
    }

    $checker = new DeadWebsites();
    $gone = [];
    foreach ($rows as $i => $row) {
        if ($i > 0) {
            // Spares rdap.org, which limits how often it may be asked.
            sleep(1);
        }

        try {
            $reason = $checker->check($row['url']);
        } catch (Throwable $e) {
            $ctx->log->put('Couldn’t check ' . $row['shortname'] . '’s website, ' . $row['url'] . ': '
                . $e->getMessage(), 4);
            continue;
        }

        if ($reason !== null) {
            $gone[] = $row['shortname'] . ': ' . trim($row['url']) . ' (' . $reason . ')';
        }
    }

    if ($gone !== []) {
        $text = implode('; ', array_slice($gone, 0, $listed));
        if (count($gone) > $listed) {
            $text .= '; and ' . (count($gone) - $listed) . ' more';
        }
        $ctx->log->put(count($gone) . ' of ' . count($rows) . ' legislators’ websites are gone, and should '
            . 'be removed from their terms (terms.url) or replaced: ' . $text . '.', 6);
    }

    return TaskResult::completed([
        'checked' => count($rows),
        'gone' => count($gone),
    ]);
};
