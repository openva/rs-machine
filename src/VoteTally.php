<?php

declare(strict_types=1);

namespace RsMachine;

/**
 * A vote's tally, total, and outcome (votes.tally, votes.total, and votes.outcome), from a vote in
 * LIS's Vote API (GetVoteByIdAsync), for vote.php and utilities/refetch_votes.php.
 *
 * The tally is the yeas, the nays, and, if any, the members who didn't vote ("39-0-1"), as it was
 * when votes came from LIS's CSV (every vote from 2023 and 2024 is in this form). Abstentions
 * aren't counted, as they weren't then. The yeas and nays are LIS's tally's, since its list of
 * members sometimes omits one (in 174 of 2026's votes); those not voting are counted from the
 * list, since LIS's tally doesn't give them. The outcome is LIS's, since some votes need more
 * than a majority, and some pass on a tie.
 *
 * Voice votes and quorum calls have no tally, so they aren't recorded as votes. LIS lists every
 * member of a voice vote as not voting.
 */
final class VoteTally
{
    /**
     * @param array<string, mixed> $vote A vote from the Vote API.
     * @return array{tally: string, total: int, outcome: string}|null Null for a voice vote, a
     *         quorum call, or anything else without a count of yeas and nays.
     */
    public static function fromLis(array $vote): ?array
    {
        if (!empty($vote['IsVoice'])) {
            return null;
        }
        if (!preg_match('/(\d+)-Y\s+(\d+)-N\b/', (string) ($vote['VoteTally'] ?? ''), $matches)) {
            return null;
        }
        $yeas = (int) $matches[1];
        $nays = (int) $matches[2];

        $not_voting = 0;
        foreach ($vote['VoteMember'] ?? [] as $member) {
            if (($member['ResponseCode'] ?? null) === 'X') {
                $not_voting++;
            }
        }

        $outcome = match ($vote['PassFail'] ?? null) {
            'P' => 'pass',
            'F' => 'fail',
            default => $yeas > $nays ? 'pass' : 'fail',
        };

        return [
            'tally' => $yeas . '-' . $nays . ($not_voting > 0 ? '-' . $not_voting : ''),
            'total' => $yeas + $nays + $not_voting,
            'outcome' => $outcome,
        ];
    }
}
