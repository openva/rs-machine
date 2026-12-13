<?php

/**
 * CHECK LEGISLATORS' WEBSITES
 *
 * Looks for current legislators' websites (terms.url) that are gone for good, with the rules in
 * RsMachine\DeadWebsites, and lists them in one message to Slack, to be removed or replaced by
 * hand. It changes nothing, and keeps nothing between runs: a site that's merely down isn't
 * reported, and a gone one is reported monthly until it's dealt with.
 *
 * Former legislators' websites aren't checked. Instead, the websites of terms that have ended are
 * pointed at the Wayback Machine's copy from before the term ended (see RsMachine\FormerWebsites),
 * up to 25 a run; utilities/archive_former_websites.php did those that ended before this did.
 */

declare(strict_types=1);

use RsMachine\DeadWebsites;
use RsMachine\FormerWebsites;
use RsMachine\TaskContext;
use RsMachine\TaskResult;

return function (TaskContext $ctx): TaskResult {

    /** How many of the gone sites are listed in the message. */
    $listed = 25;

    /** How many ended terms' websites are pointed at the Wayback Machine per run. */
    $archived_per_run = 25;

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

    $checker = new DeadWebsites();
    $gone = [];
    foreach ($rows as $i => $row) {
        if ($i > 0) {
            // Spares the registries' RDAP servers, which limit how often they may be asked.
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

    ['results' => $results, 'stopped' => $stopped] = new FormerWebsites()->archive(
        $ctx->dbh,
        $ctx->memcached,
        new DateTimeImmutable('today'),
        true,
        $archived_per_run
    );
    $archived = [];
    $unarchived = 0;
    foreach ($results as $result) {
        if ($result['capture'] === null) {
            $unarchived++;
        } else {
            $archived[] = 'term ' . $result['term_id'] . ' (' . $result['capture'] . ')';
        }
    }
    if ($stopped !== null) {
        // The Wayback Machine is sometimes down for days; the rest are tried again next month.
        $ctx->log->put('Stopped pointing former legislators’ websites at the Wayback Machine: ' . $stopped, 4);
    }
    if ($archived !== []) {
        $ctx->log->put('Pointed ' . count($archived) . ' former legislators’ websites at the Wayback '
            . 'Machine’s copies from before their terms ended: ' . implode('; ', $archived) . '.', 3);
    }

    return TaskResult::completed([
        'checked' => count($rows),
        'gone' => count($gone),
        'archived' => count($archived),
        'no_capture' => $unarchived,
    ]);
};
