<?php

declare(strict_types=1);

namespace RsMachine;

/**
 * Legislators' earlier terms, from LIS's lists of each session's members, for the terms table.
 *
 * terms has, for many legislators, only their latest term: a senator's years in the House, for
 * instance, are often missing. LIS lists the members of each session (Member/api/
 * getactivemembersasync), each by a member record ("MemberID") for each time they served in a
 * chamber, with the dates of that service, and their district and party during the session. This
 * works out, from those lists for the sessions in our sessions table, the terms that terms lacks,
 * and the corrections to its existing terms that they call for. It changes nothing itself (see
 * utilities/backfill_terms.php), and makes no requests, so that it can be tested with sample data.
 *
 * - A member record is matched to a person in people by, in order: the member number of one of
 *   the person's terms ("H0143" is a House term with lis_id 143), which LIS never reuses; LIS's
 *   IdentityID, shared by a person's member records (usually: not always), when another of its
 *   records was matched; their last and first names, from people.name or people.name_formal; and
 *   their last name and first initial. A name must match one person only. Nobody is added to
 *   people: only the terms of people we have.
 * - A member record becomes a term for each run of sessions in which its district and party were
 *   the same. (A district's ID changes with each redistricting, even if its number doesn't.) The
 *   first starts when LIS says their service began, and the last ends when it says it ended. Each
 *   other starts the day after the previous one's last session ended.
 * - A term isn't added where the person already has a term in that chamber, give or take a month
 *   (because the sources' dates differ by a few days). Existing terms are left as they are, but
 *   for this: where one overlaps a term being added, and LIS says that the service it records
 *   began later, or ended earlier, than it says, its date is corrected. (Many begin on placeholder
 *   dates, like 2002-01-01, from before the person's earlier terms were known.)
 */
final class EarlierTerms
{
    /** How many days an existing term's dates may differ from LIS's and still be the same term. */
    public const LEEWAY_DAYS = 31;

    /**
     * Member records whose dates in LIS are wrong, by member number, and why. Nothing is added or
     * corrected from them; fix their terms by hand.
     */
    public const SKIP = [
        // Albert Pollard: one record for 1999 to 2012, but he left after the 2005 election and
        // returned in January 2008. LIS lists him as serving in 2006 and not in 2007, so his
        // terms would have the wrong dates. Term 324 should start on 2008-01-09.
        'H0132' => 'one record across a gap from 2006 to 2008',
    ];

    /**
     * Work out the terms to add, and the corrections to make.
     *
     * @param array<int,array{id:int|string,lis_id:string,date_started:string,date_ended:?string}> $sessions
     *     Our sessions.
     * @param array<string,array<int,array<string,mixed>>> $rosters Each session's members, as LIS
     *     lists them, by LIS session code ("20061", which is "20" and sessions.lis_id).
     * @param array<int,array{id:int|string,name:string,name_formal:?string}> $people
     * @param array<int,array<string,mixed>> $terms Our terms (id, person_id, name_formatted,
     *     lis_id, chamber, party, date_started, date_ended, place).
     * @param array<int,array{id:int|string,chamber:string,number:int|string,date_started:?string,date_ended:?string}> $districts
     *
     * @return array{
     *     add: list<array<string,mixed>>,
     *     correct: list<array{term_id:int,person_id:int,field:string,from:?string,to:?string}>,
     *     unmatched: list<array<string,mixed>>,
     *     problems: list<string>,
     *     matched: array<string,int>
     * }
     *     add: the terms to insert (columns of terms, and "member" and "how", for reporting).
     *     correct: the dates of existing terms to change. unmatched: the member records that match
     *     nobody. problems: what couldn't be done, and why. matched: how many member records were
     *     matched in each way.
     */
    public static function plan(array $sessions, array $rosters, array $people, array $terms, array $districts): array
    {
        $ordered = self::ordered($sessions);
        $stints = self::stints($sessions, $rosters);
        $problems = [];
        foreach ($stints as $member_id => $stint) {
            $number = $stint['member']['MemberNumber'];
            if (isset(self::SKIP[$number])) {
                $problems[] = $number . ' (' . ($stint['member']['ListDisplayName'] ?? '') . ') skipped: '
                    . self::SKIP[$number] . '; fix their terms by hand';
                unset($stints[$member_id]);
            }
        }
        [$person_of, $how] = self::match($stints, $people, $terms);

        $terms_by_person = [];
        foreach ($terms as $term) {
            $terms_by_person[(int) $term['person_id']][] = $term;
        }

        $add = [];
        $extended = [];
        foreach ($stints as $member_id => $stint) {
            if (!isset($person_of[$member_id])) {
                continue;
            }
            $person_id = $person_of[$member_id];
            $chamber = self::chamber($stint['member']);
            $existing = array_filter(
                $terms_by_person[$person_id] ?? [],
                static fn(array $term): bool => $term['chamber'] === $chamber
            );

            // Sessions whose district isn't known are reported only for those with nothing in this
            // chamber already.
            $stint_problems = [];
            $periods = self::periods($stint, $districts, $ordered, $stint_problems);
            if ($existing === []) {
                array_push($problems, ...$stint_problems);
            }
            foreach ($periods as $period) {
                foreach (self::uncovered($period, $existing) as $piece) {
                    $extension = self::extension($piece, $existing, self::number($stint['member']));
                    if ($extension !== null) {
                        $extended[] = $extension + ['person_id' => $person_id];
                        continue;
                    }
                    $add[] = self::term($piece, $stint['member'], $person_id, $people, $terms_by_person[$person_id] ?? [])
                        + ['member' => $stint['member']['MemberNumber'], 'how' => $how[$member_id]];
                }
            }
        }

        // Each term's date is changed once: if it's both extended and corrected, that's reported.
        $correct = [];
        foreach (array_merge($extended, self::corrections($add, $terms, $stints)) as $change) {
            $key = $change['term_id'] . ' ' . $change['field'];
            if (isset($correct[$key]) && $correct[$key]['to'] !== $change['to']) {
                $problems[] = 'Term ' . $change['term_id'] . "'s " . $change['field'] . ' would be changed to both '
                    . $correct[$key]['to'] . ' and ' . $change['to'] . '; left as it is';
                $correct[$key]['conflict'] = true;
                continue;
            }
            $correct[$key] = $change;
        }
        $correct = array_values(array_filter($correct, static fn(array $c): bool => empty($c['conflict'])));

        $unmatched = [];
        foreach ($stints as $member_id => $stint) {
            if (!isset($person_of[$member_id])) {
                $unmatched[] = $stint['member'];
            }
        }

        return [
            'add' => $add,
            'correct' => $correct,
            'unmatched' => $unmatched,
            'problems' => $problems,
            'matched' => array_count_values($how),
        ];
    }

    /**
     * Make the changes that plan() worked out: add its terms, and correct its terms' dates, all or
     * none of them. A correction is made only if the term's date is still what the plan found.
     *
     * @return array{added:int,corrected:int}
     * @throws \RuntimeException If a term's date has changed since, in which case nothing is changed.
     */
    public static function apply(\PDO $dbh, array $plan): array
    {
        $insert = $dbh->prepare(
            'INSERT INTO terms
                (person_id, name_formatted, lis_shortname, lis_id, chamber, party, district_id,
                 date_started, date_ended, place, partisanship, date_created, date_modified)
            VALUES
                (:person_id, :name_formatted, :lis_shortname, :lis_id, :chamber, :party, :district_id,
                 :date_started, :date_ended, :place, 0, NOW(), NOW())'
        );
        $updates = [
            'date_started' => $dbh->prepare('UPDATE terms SET date_started = :to, date_modified = NOW()
                WHERE id = :id AND date_started <=> :from'),
            'date_ended' => $dbh->prepare('UPDATE terms SET date_ended = :to, date_modified = NOW()
                WHERE id = :id AND date_ended <=> :from'),
        ];

        $dbh->beginTransaction();
        try {
            foreach ($plan['add'] as $term) {
                $insert->execute([
                    ':person_id' => $term['person_id'],
                    ':name_formatted' => $term['name_formatted'],
                    ':lis_shortname' => $term['lis_shortname'],
                    ':lis_id' => $term['lis_id'],
                    ':chamber' => $term['chamber'],
                    ':party' => $term['party'],
                    ':district_id' => $term['district_id'],
                    ':date_started' => $term['date_started'],
                    ':date_ended' => $term['date_ended'],
                    ':place' => $term['place'],
                ]);
            }
            foreach ($plan['correct'] as $change) {
                $update = $updates[$change['field']];
                $update->execute([':to' => $change['to'], ':id' => $change['term_id'], ':from' => $change['from']]);
                if ($update->rowCount() !== 1) {
                    throw new \RuntimeException('Term ' . $change['term_id'] . "'s " . $change['field']
                        . ' is no longer ' . ($change['from'] ?? 'empty') . '; nothing was changed');
                }
            }
            $dbh->commit();
        } catch (\Throwable $e) {
            $dbh->rollBack();
            throw $e;
        }

        return ['added' => count($plan['add']), 'corrected' => count($plan['correct'])];
    }

    /**
     * Each member record that served during our sessions, with its district and party in each.
     *
     * LIS's lists include some who didn't serve during the session, not all of whom are marked as
     * such. A member is counted as serving in a session if their record for it is "Active", or if
     * not, if they left during it: their service ended during it, having begun before it, and they
     * were serving when they were last listed (if they were). The
     * rest are some who hadn't yet taken office, and some who had left it, for whom LIS sometimes
     * gives a placeholder end date (2020-09-26, for many of those who left in January 2020). A
     * member who is listed but not serving, after the last session they served in, is taken to
     * have left when that session began ("departed").
     *
     * @return array<int,array{member:array<string,mixed>,sessions:list<array{i:int,start:string,end:string,district:int,party:string}>,departed?:string}>
     *     By MemberID, with its sessions in order: "i" is the session's place among all of them, in
     *     order (see ordered()). "member" is its latest record.
     */
    public static function stints(array $sessions, array $rosters): array
    {
        $stints = [];
        $listed = [];
        $was_serving = [];
        foreach (self::ordered($sessions) as $i => $session) {
            $start = $session['start'];
            $end = $session['end'];
            foreach ($rosters['20' . $session['lis_id']] ?? [] as $member) {
                if (!is_array($member) || empty($member['MemberID']) || empty($member['MemberNumber'])) {
                    continue;
                }
                $id = (int) $member['MemberID'];
                $began = self::date($member['ServiceBeginDate'] ?? null);
                $ended = self::date($member['ServiceEndDate'] ?? null);
                $active = ($member['MemberStatus'] ?? null) === 'Active';
                $left_during = $ended !== null && $ended >= $start && $ended <= $end
                    && ($began === null || $began <= $start) && ($was_serving[$id] ?? true);
                $serving = ($active || $left_during)
                    && !($began !== null && $began > $end) && !($ended !== null && $ended < $start);
                $was_serving[$id] = $serving;
                if (!$serving) {
                    $listed[$id][] = $start;
                    continue;
                }
                $stints[$id]['member'] = $member;
                $stints[$id]['sessions'][] = [
                    'i' => $i,
                    'start' => $start,
                    'end' => $end,
                    'district' => self::districtNumber($member),
                    'party' => strtoupper(trim((string) ($member['PartyCode'] ?? ''))),
                ];
            }
        }

        foreach ($stints as $id => $stint) {
            $last = $stint['sessions'][count($stint['sessions']) - 1]['start'];
            foreach ($listed[$id] ?? [] as $start) {
                if ($start > $last) {
                    $stints[$id]['departed'] = $start;
                    break;
                }
            }
        }

        return $stints;
    }

    /**
     * Our sessions, in order, with their dates.
     *
     * @return list<array{lis_id:string,start:string,end:string}>
     */
    public static function ordered(array $sessions): array
    {
        $ordered = [];
        foreach ($sessions as $session) {
            $start = self::date($session['date_started'] ?? null);
            if ($start === null) {
                continue;
            }
            $ordered[] = [
                'lis_id' => (string) $session['lis_id'],
                'start' => $start,
                'end' => self::date($session['date_ended'] ?? null) ?? $start,
            ];
        }
        usort($ordered, static fn(array $a, array $b): int => strcmp($a['start'], $b['start']));

        return $ordered;
    }

    /**
     * A member's district's number: from its name ("78th"), or else from its ID, which is the same
     * (LIS names some districts "*th").
     */
    private static function districtNumber(array $member): int
    {
        $number = (int) preg_replace('/\D/', '', (string) ($member['DistrictName'] ?? ''));

        return $number > 0 ? $number : (int) ($member['DistrictID'] ?? 0);
    }

    /**
     * Which person each member record is.
     *
     * @return array{0:array<int,int>,1:array<int,string>} By MemberID: the person's ID, and how
     *     they were matched ("member number", "identity", "name", or "initial").
     */
    public static function match(array $stints, array $people, array $terms): array
    {
        $person_of = [];
        $how = [];

        // By the member number of one of their terms.
        $by_number = [];
        foreach ($terms as $term) {
            $number = (int) preg_replace('/\D/', '', (string) ($term['lis_id'] ?? ''));
            if ($number > 0) {
                $by_number[$term['chamber'] . ' ' . $number] = (int) $term['person_id'];
            }
        }
        foreach ($stints as $id => $stint) {
            $key = self::chamber($stint['member']) . ' ' . self::number($stint['member']);
            if (isset($by_number[$key])) {
                $person_of[$id] = $by_number[$key];
                $how[$id] = 'member number';
            }
        }

        // By LIS's identity, where it leads to one person.
        $by_identity = [];
        foreach ($person_of as $id => $person_id) {
            $identity = $stints[$id]['member']['IdentityID'] ?? null;
            if ($identity !== null) {
                $by_identity[$identity][$person_id] = true;
            }
        }
        foreach ($stints as $id => $stint) {
            $identity = $stint['member']['IdentityID'] ?? null;
            if (!isset($person_of[$id]) && $identity !== null && count($by_identity[$identity] ?? []) === 1) {
                $person_of[$id] = (int) array_key_first($by_identity[$identity]);
                $how[$id] = 'identity';
            }
        }

        // By name, and then by last name and first initial, where either matches one person.
        $by_name = [];
        $by_initial = [];
        foreach ($people as $person) {
            foreach ([self::nameFromList((string) $person['name']), self::nameFromFormal((string) ($person['name_formal'] ?? ''))] as $name) {
                if ($name === null) {
                    continue;
                }
                $by_name[$name[0] . ', ' . $name[1]][(int) $person['id']] = true;
                $by_initial[$name[0] . ', ' . substr($name[1], 0, 1)][(int) $person['id']] = true;
            }
        }
        foreach (['name' => $by_name, 'initial' => $by_initial] as $way => $index) {
            foreach ($stints as $id => $stint) {
                if (isset($person_of[$id])) {
                    continue;
                }
                $name = self::nameFromList((string) ($stint['member']['ListDisplayName'] ?? ''));
                if ($name === null) {
                    continue;
                }
                $key = $way === 'name' ? $name[0] . ', ' . $name[1] : $name[0] . ', ' . substr($name[1], 0, 1);
                if (count($index[$key] ?? []) === 1) {
                    $person_of[$id] = (int) array_key_first($index[$key]);
                    $how[$id] = $way;
                }
            }
        }

        return [$person_of, $how];
    }

    /**
     * A member record's runs of consecutive sessions with the same district and party, with their
     * dates.
     *
     * A run that's followed by the next session starts the day after the previous one's last
     * session ended (or when their service began, for the first), and ends when its last session
     * does (or when their service ended, or the day before they departed, for the last). Where
     * they're missing from sessions (out of office, as Mark Dudenhefer was in 2014 and 2015, under
     * the same member record), the run before ends the day before the first session they missed,
     * and the run after starts the day after the last one ended.
     *
     * @param list<array{lis_id:string,start:string,end:string}> $ordered All of our sessions, from
     *     ordered().
     * @param list<string> $problems Gets a description of any session whose district isn't known.
     *
     * @return list<array{chamber:string,district_id:int,district:int,party:string,date_started:string,date_ended:?string,sessions:list<string>}>
     *     "sessions" holds the start dates of the run's sessions.
     */
    public static function periods(array $stint, array $districts, array $ordered, array &$problems = []): array
    {
        $member = $stint['member'];
        $chamber = self::chamber($member);

        $runs = [];
        foreach ($stint['sessions'] as $session) {
            $district_id = self::districtId($districts, $chamber, $session['district'], $session['start']);
            if ($district_id === null) {
                $problems[] = $member['MemberNumber'] . ' (' . ($member['ListDisplayName'] ?? '') . '): no ' . $chamber
                    . ' district ' . $session['district'] . ' on ' . $session['start'];
                continue;
            }
            $last = $runs === [] ? null : $runs[count($runs) - 1];
            if (
                $last !== null && $last['district_id'] === $district_id && $last['party'] === $session['party']
                && $last['last_i'] === $session['i'] - 1
            ) {
                $runs[count($runs) - 1]['last_i'] = $session['i'];
                $runs[count($runs) - 1]['sessions'][] = $session['start'];
            } else {
                $runs[] = [
                    'district_id' => $district_id,
                    'district' => $session['district'],
                    'party' => $session['party'],
                    'first_i' => $session['i'],
                    'last_i' => $session['i'],
                    'sessions' => [$session['start']],
                ];
            }
        }

        $periods = [];
        foreach ($runs as $n => $run) {
            if ($n === 0) {
                $started = self::date($member['ServiceBeginDate'] ?? null) ?? $ordered[$run['first_i']]['start'];
            } elseif ($runs[$n - 1]['last_i'] === $run['first_i'] - 1) {
                $started = self::addDays($ordered[$runs[$n - 1]['last_i']]['end'], 1);
            } else {
                $started = self::addDays($ordered[$run['first_i'] - 1]['end'], 1);
            }

            if ($n === count($runs) - 1) {
                $ended = self::date($member['ServiceEndDate'] ?? null);
                if (isset($stint['departed'])) {
                    $ended = self::earlier($ended, self::addDays($stint['departed'], -1));
                }
            } elseif ($runs[$n + 1]['first_i'] === $run['last_i'] + 1) {
                $ended = $ordered[$run['last_i']]['end'];
            } else {
                $ended = self::addDays($ordered[$run['last_i'] + 1]['start'], -1);
            }

            $periods[] = [
                'chamber' => $chamber,
                'district_id' => $run['district_id'],
                'district' => $run['district'],
                'party' => $run['party'],
                'date_started' => $started,
                'date_ended' => $ended,
                'sessions' => $run['sessions'],
            ];
        }

        return $periods;
    }

    /**
     * The parts of a period that a person's existing terms in the chamber don't cover: those with
     * a session that began more than LEEWAY_DAYS from any of them.
     *
     * @return list<array<string,mixed>> The period, or pieces of it, or nothing.
     */
    public static function uncovered(array $period, array $existing): array
    {
        $pieces = [$period];
        foreach ($existing as $term) {
            $from = self::date($term['date_started'] ?? null) ?? '0001-01-01';
            $to = self::date($term['date_ended'] ?? null);
            $next = [];
            foreach ($pieces as $piece) {
                // Before the term, and after it.
                if ($piece['date_started'] < $from) {
                    $next[] = ['date_ended' => self::earlier($piece['date_ended'], self::addDays($from, -1))] + $piece;
                }
                if ($to !== null && ($piece['date_ended'] === null || $piece['date_ended'] > $to)) {
                    $next[] = ['date_started' => max($piece['date_started'], self::addDays($to, 1))] + $piece;
                }
            }
            $pieces = [];
            foreach ($next as $piece) {
                $piece['sessions'] = array_values(array_filter(
                    $piece['sessions'],
                    static fn(string $start): bool => $start >= $piece['date_started']
                        && ($piece['date_ended'] === null || $start <= $piece['date_ended'])
                        && ($start < self::addDays($from, -self::LEEWAY_DAYS)
                            || ($to !== null && $start > self::addDays($to, self::LEEWAY_DAYS)))
                ));
                if ($piece['sessions'] !== []) {
                    $pieces[] = $piece;
                }
            }
        }

        return $pieces;
    }

    /**
     * Where a piece of a member record's service that no term covers is next to an existing term
     * for that member record, in the same district and of the same party, the change to that
     * term's dates that would cover it, instead of adding a term beside it.
     *
     * @return array{term_id:int,field:string,from:?string,to:?string}|null
     */
    public static function extension(array $piece, array $existing, int $number): ?array
    {
        foreach ($existing as $term) {
            if (
                (int) preg_replace('/\D/', '', (string) ($term['lis_id'] ?? '')) !== $number
                || (int) ($term['district_id'] ?? 0) !== $piece['district_id']
                || strtoupper((string) ($term['party'] ?? '')) !== $piece['party']
            ) {
                continue;
            }
            $from = self::date($term['date_started'] ?? null);
            $to = self::date($term['date_ended'] ?? null);
            if ($from !== null && $piece['date_ended'] !== null && self::addDays($piece['date_ended'], 1) === $from) {
                return ['term_id' => (int) $term['id'], 'field' => 'date_started', 'from' => $from,
                    'to' => $piece['date_started']];
            }
            if ($to !== null && self::addDays($to, 1) === $piece['date_started']) {
                return ['term_id' => (int) $term['id'], 'field' => 'date_ended', 'from' => $to,
                    'to' => $piece['date_ended']];
            }
        }

        return null;
    }

    /**
     * The corrections to existing terms that overlap terms being added: where LIS says the
     * service that an existing term records began later, or ended earlier.
     *
     * @return list<array{term_id:int,person_id:int,field:string,from:?string,to:?string}>
     */
    public static function corrections(array $add, array $terms, array $stints): array
    {
        // The member record of each existing term, by its member number.
        $stint_of = [];
        foreach ($stints as $stint) {
            $stint_of[self::chamber($stint['member']) . ' ' . self::number($stint['member'])] = $stint['member'];
        }

        $corrections = [];
        foreach ($terms as $term) {
            $number = (int) preg_replace('/\D/', '', (string) ($term['lis_id'] ?? ''));
            $member = $stint_of[$term['chamber'] . ' ' . $number] ?? null;
            if ($number === 0 || $member === null) {
                continue;
            }
            $from = self::date($term['date_started'] ?? null);
            $to = self::date($term['date_ended'] ?? null);
            $began = self::date($member['ServiceBeginDate'] ?? null);
            $ended = self::date($member['ServiceEndDate'] ?? null);
            $correct = [];
            foreach ($add as $new) {
                if ((int) $new['person_id'] !== (int) $term['person_id']) {
                    continue;
                }
                // A term being added overlaps its beginning, before LIS says it began.
                if (
                    $began !== null && ($from === null || $began > $from)
                    && $new['date_started'] < $began
                    && ($new['date_ended'] === null || $from === null || $new['date_ended'] >= $from)
                ) {
                    $correct['date_started'] = ['term_id' => (int) $term['id'], 'person_id' => (int) $term['person_id'],
                        'field' => 'date_started', 'from' => $from, 'to' => $began];
                }
                // Or its end, after LIS says it ended.
                if (
                    $ended !== null && ($to === null || $ended < $to)
                    && ($new['date_ended'] === null || $new['date_ended'] > $ended)
                    && ($to === null || $new['date_started'] <= $to)
                ) {
                    $correct['date_ended'] = ['term_id' => (int) $term['id'], 'person_id' => (int) $term['person_id'],
                        'field' => 'date_ended', 'from' => $to, 'to' => $ended];
                }
            }
            array_push($corrections, ...array_values($correct));
        }

        return $corrections;
    }

    /**
     * The row of terms for a period of a member record.
     *
     * Its name_formatted is like that of the person's nearest term ("Del. John Cosgrove
     * (R-Chesapeake)"), for the chamber and party of this one, with that term's place (the
     * district office's location, which LIS's lists don't give), or the district's number if it
     * has none.
     */
    private static function term(array $period, array $member, int $person_id, array $people, array $their_terms): array
    {
        $nearest = null;
        foreach ($their_terms as $term) {
            $distance = abs(strtotime((string) self::date($term['date_started'] ?? null) ?: '2000-01-01') - strtotime($period['date_started']));
            if ($nearest === null || $distance < $nearest[0]) {
                $nearest = [$distance, $term];
            }
        }
        $nearest = $nearest[1] ?? null;

        $name = null;
        if ($nearest !== null && preg_match('/^(?:Del\.|Sen\.|Rep\.)\s+(.+?)\s*\(/', (string) $nearest['name_formatted'], $m)) {
            $name = $m[1];
        }
        if ($name === null) {
            foreach ($people as $person) {
                if ((int) $person['id'] === $person_id) {
                    $parts = array_map('trim', explode(',', (string) $person['name'], 2));
                    $name = trim(($parts[1] ?? '') . ' ' . $parts[0]);
                }
            }
        }
        $place = trim((string) ($nearest['place'] ?? ''));
        $suffix = $place !== '' ? $place : (string) $period['district'];

        return [
            'person_id' => $person_id,
            'name_formatted' => ($period['chamber'] === 'senate' ? 'Sen.' : 'Del.') . ' ' . $name
                . ' (' . ($period['party'] !== '' ? $period['party'] : '?') . '-' . $suffix . ')',
            'lis_shortname' => mb_substr(mb_strtolower(trim((string) ($member['PatronDisplayName'] ?? ''))), 0, 32),
            'lis_id' => self::number($member),
            'chamber' => $period['chamber'],
            'party' => $period['party'],
            'district_id' => $period['district_id'],
            'date_started' => $period['date_started'],
            'date_ended' => $period['date_ended'],
            'place' => $place !== '' ? $place : null,
        ];
    }

    /**
     * The ID of the district with this number on this date.
     */
    public static function districtId(array $districts, string $chamber, int $number, string $date): ?int
    {
        foreach ($districts as $district) {
            if (
                $district['chamber'] === $chamber && (int) $district['number'] === $number
                && (self::date($district['date_started'] ?? null) ?? '0001-01-01') <= $date
                && (self::date($district['date_ended'] ?? null) === null || self::date($district['date_ended']) >= $date)
            ) {
                return (int) $district['id'];
            }
        }

        return null;
    }

    /**
     * "Cosgrove, John A., Jr." as ["cosgrove", "john"].
     *
     * @return array{0:string,1:string}|null
     */
    public static function nameFromList(string $name): ?array
    {
        $parts = array_map('trim', explode(',', self::fold($name)));
        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return [$parts[0], explode(' ', $parts[1])[0]];
    }

    /**
     * "William C. Mims" (or "John A. Cosgrove, Jr.") as ["mims", "william"].
     *
     * @return array{0:string,1:string}|null
     */
    public static function nameFromFormal(string $name): ?array
    {
        $words = preg_split('/\s+/', trim(explode(',', self::fold($name))[0]));
        $words = array_values(array_filter($words, static fn(string $w): bool => !in_array($w, ['jr', 'sr', 'ii', 'iii', 'iv'], true)));
        if (count($words) < 2) {
            return null;
        }

        return [$words[count($words) - 1], $words[0]];
    }

    /** Lowercase, without accents or punctuation other than commas and spaces. */
    private static function fold(string $name): string
    {
        $name = mb_strtolower($name);
        if (function_exists('iconv')) {
            $name = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        }

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z, ]/', '', $name)));
    }

    private static function chamber(array $member): string
    {
        return strtoupper((string) ($member['ChamberCode'] ?? substr((string) $member['MemberNumber'], 0, 1))) === 'S'
            ? 'senate' : 'house';
    }

    private static function number(array $member): int
    {
        return (int) preg_replace('/\D/', '', (string) $member['MemberNumber']);
    }

    /** "2013-08-16T00:00:00" as "2013-08-16", and placeholders as null. */
    private static function date($value): ?string
    {
        $value = substr(trim((string) $value), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && $value !== '0000-00-00' ? $value : null;
    }

    private static function addDays(string $date, int $days): string
    {
        return date('Y-m-d', strtotime($date . ' ' . ($days >= 0 ? '+' : '') . $days . ' days'));
    }

    private static function earlier(?string $a, string $b): string
    {
        return $a === null ? $b : min($a, $b);
    }
}
