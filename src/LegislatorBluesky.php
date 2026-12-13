<?php

declare(strict_types=1);

namespace RsMachine;

use PDO;

/**
 * Legislators' Bluesky accounts (people.bluesky), found on their own websites (terms.url), for
 * cron/legislators.php, which checks each legislator it refreshes or adds.
 *
 * It runs unattended, so it trusts only what a legislator's website says, as the website's
 * BlueskyAccounts::from_website() reads it: the account whose handle is the website's domain, or
 * else the one account the website links to, either only if it has the legislator's name. It never
 * searches for accounts by name, which finds namesakes and impostors. (richmondsunlight.com's
 * deploy/bluesky-candidates.php does that, for a person to review.)
 *
 * And it only fills in a handle that's missing. One that's stored was set by hand, or found here
 * before, so it's never changed or removed; if the website names another account, that's logged
 * instead. Nor is an account given to two people. Each addition is logged, at level 5, so that it
 * can be reviewed afterward, and so is each account a website names that isn't taken.
 */
final readonly class LegislatorBluesky
{
    public function __construct(
        private PDO $dbh,
        private \BlueskyAccounts $bluesky,
        private \Log $log,
    ) {
    }

    /**
     * Check the website of the legislator serving a term, and store the account it names if they
     * have none. Returns the handle stored, or null if none was.
     */
    public function check(int $term_id): ?string
    {
        $stmt = $this->dbh->prepare(
            'SELECT terms.person_id, terms.url, terms.name_formatted, people.name, people.name_formal,
                people.bluesky
            FROM terms
            JOIN people ON people.id = terms.person_id
            WHERE terms.id = ?'
        );
        $stmt->execute([$term_id]);
        $legislator = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($legislator === false || trim((string) $legislator['url']) === '') {
            return null;
        }

        $who = 'the website of ' . $legislator['name_formatted'] . ' (' . $legislator['url'] . ')';
        $found = $this->bluesky->from_website($legislator);
        if ($found['problem'] !== null) {
            $this->log->put('No Bluesky account was taken from ' . $who . ': ' . $found['problem'] . '.', 4);
        }
        $handle = $found['handle'];
        if ($handle === null) {
            return null;
        }

        $stored = trim((string) $legislator['bluesky']);
        if ($stored !== '') {
            if (strcasecmp($stored, $handle) !== 0) {
                $this->log->put(ucfirst($who) . ' names the Bluesky account ' . $handle . ', but we have '
                    . $stored . ', which wasn’t changed.', 5);
            }
            return null;
        }

        $stmt = $this->dbh->prepare('SELECT shortname FROM people WHERE bluesky = ? AND id <> ? LIMIT 1');
        $stmt->execute([$handle, $legislator['person_id']]);
        $other = $stmt->fetchColumn();
        if ($other !== false) {
            $this->log->put(ucfirst($who) . ' names the Bluesky account ' . $handle . ', but that’s ' . $other
                . '’s, so it wasn’t added.', 5);
            return null;
        }

        $stmt = $this->dbh->prepare(
            'UPDATE people SET bluesky = ?, date_modified = NOW()
            WHERE id = ? AND (bluesky IS NULL OR bluesky = "")'
        );
        $stmt->execute([$handle, $legislator['person_id']]);
        if ($stmt->rowCount() === 0) {
            return null;
        }
        $this->log->put('Added the Bluesky account ' . $handle . ' for ' . $legislator['name_formatted']
            . ', from their website (' . $legislator['url'] . ').', 5);
        return $handle;
    }
}
