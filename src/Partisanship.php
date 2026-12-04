<?php

declare(strict_types=1);

namespace RsMachine;

use Legislator;
use PDO;

/**
 * How partisan a legislator is, from whom they copatron bills with, on a scale of 0 (Democratic)
 * to 100 (Republican), for terms.partisanship, which the website shows on legislators' pages.
 *
 * It's the average of up to three measures, each the share of the most common party among: the
 * chief patrons of the bills they copatron; the copatrons of the bills they introduce; and all of
 * the copatrons of the bills they copatron. Each person is counted in the party of the term they
 * were serving when the bill was introduced.
 *
 * Every reference to a legislator here is a person ID (people.id), and a score is stored on the
 * person's current term. (Until December 2026, cron/partisanship.php stored it on the term whose
 * ID was the person's ID, which, for anyone who took office after 2023, was somebody else's.)
 */
final class Partisanship
{
    /**
     * A person's score, or null if they've copatroned nothing, and nobody has copatroned their bills.
     */
    public static function forPerson(PDO $dbh, int $person_id): ?int
    {
        $measures = [];
        foreach (self::partyCounts($dbh, $person_id) as $counts) {
            $measure = self::measure($counts);
            if ($measure !== null) {
                $measures[] = $measure;
            }
        }

        return self::average($measures);
    }

    /**
     * For each of the three measures, how many people of each party, by party code. (Those whose
     * party isn't known, as for a bill with no chief patron, are counted under "".)
     *
     * Copatronages are counted by person and date first, and then each person's term is looked up,
     * once for each date, since looking it up for each copatronage is slow (some legislators'
     * bills have tens of thousands). DISTINCT keeps MariaDB from merging the counts into the outer
     * query, which would undo that.
     *
     * @return list<array<string,int>>
     */
    public static function partyCounts(PDO $dbh, int $person_id): array
    {
        $id = (int) $person_id;
        $queries = [
            // The chief patrons of the bills that they copatron (in the bill's chamber).
            'SELECT DISTINCT bills.chief_patron_id AS person, bills.date_introduced AS date,
                bills.chamber AS chamber, COUNT(*) AS number
            FROM bills_copatrons
            INNER JOIN bills ON bills.id = bills_copatrons.bill_id
            WHERE bills_copatrons.legislator_id = ' . $id . '
            GROUP BY bills.chief_patron_id, bills.date_introduced, bills.chamber',

            // The copatrons of the bills that they introduce.
            'SELECT DISTINCT bills_copatrons.legislator_id AS person, bills.date_introduced AS date,
                NULL AS chamber, COUNT(*) AS number
            FROM bills_copatrons
            INNER JOIN bills ON bills.id = bills_copatrons.bill_id
            WHERE bills.chief_patron_id = ' . $id . '
            GROUP BY bills_copatrons.legislator_id, bills.date_introduced',

            // All of the copatrons of the bills that they copatron (them included).
            'SELECT DISTINCT bills_copatrons.legislator_id AS person, bills.date_introduced AS date,
                NULL AS chamber, COUNT(*) AS number
            FROM bills_copatrons
            INNER JOIN bills ON bills.id = bills_copatrons.bill_id
            WHERE bills_copatrons.bill_id IN
                (SELECT bill_id FROM bills_copatrons WHERE legislator_id = ' . $id . ')
            GROUP BY bills_copatrons.legislator_id, bills.date_introduced',
        ];

        $all = [];
        foreach ($queries as $i => $query) {
            // A chief patron is matched to their term in the bill's chamber; a copatron may be
            // from either chamber.
            $join = $i === 0
                ? Legislator::termJoin('counts.person', 'counts.date', 'counts.chamber')
                : Legislator::termJoin('counts.person', 'counts.date');
            $rows = $dbh->query(
                'SELECT terms.party, SUM(counts.number) AS number
                FROM (' . $query . ') AS counts' . $join . '
                GROUP BY terms.party'
            )->fetchAll(PDO::FETCH_ASSOC);

            $counts = [];
            foreach ($rows as $row) {
                $counts[(string) $row['party']] = (int) $row['number'];
            }
            $all[] = $counts;
        }

        return $all;
    }

    /**
     * One measure, from the number of people of each party: the share of the most common party,
     * 0-100, which, if that party is the Democrats', is turned around, so that 0 is Democratic and
     * 100 Republican. Null if there's nobody.
     *
     * @param array<string,int> $counts By party code.
     */
    public static function measure(array $counts): ?int
    {
        $total = array_sum($counts);
        if ($total <= 0) {
            return null;
        }
        arsort($counts);
        $share = (int) round(current($counts) / $total * 100);

        return (string) key($counts) === 'D' && $share > 50 ? 100 - $share : $share;
    }

    /**
     * @param list<int> $measures
     */
    public static function average(array $measures): ?int
    {
        return $measures === [] ? null : (int) round(array_sum($measures) / count($measures));
    }

    /**
     * Each current legislator's current term (or, for members-elect, the one they're about to
     * begin), by person ID.
     *
     * @return array<int,int> Person ID => term ID.
     */
    public static function currentTerms(PDO $dbh): array
    {
        $rows = $dbh->query(
            'SELECT people.id AS person_id, terms.id AS term_id
            FROM people' . Legislator::termJoin('people.id', 'CURDATE()') . '
            WHERE terms.date_ended IS NULL OR terms.date_ended >= CURDATE()'
        )->fetchAll(PDO::FETCH_ASSOC);

        $terms = [];
        foreach ($rows as $row) {
            $terms[(int) $row['person_id']] = (int) $row['term_id'];
        }

        return $terms;
    }

    /**
     * A person's latest term (whether or not they're serving now), or null if they have none.
     */
    public static function latestTerm(PDO $dbh, int $person_id): ?int
    {
        $stmt = $dbh->prepare('SELECT id FROM terms WHERE person_id = ? ORDER BY date_started DESC, id DESC LIMIT 1');
        $stmt->execute([$person_id]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public static function store(PDO $dbh, int $term_id, int $score): void
    {
        $stmt = $dbh->prepare('UPDATE terms SET partisanship = ? WHERE id = ?');
        $stmt->execute([$score, $term_id]);
    }
}
