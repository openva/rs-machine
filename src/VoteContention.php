<?php

declare(strict_types=1);

namespace RsMachine;

/**
 * How contested a vote was (votes.contested), from 0, unanimous, to 1, an even split, counting only
 * the yeas and nays.
 *
 * cleanup.php used to score only tallies with abstentions ("20-19-1"), and gave every tally
 * without them ("10-3") a 0, whatever it was: 54,819 votes, as of December 2026.
 */
final class VoteContention
{
    /**
     * @param string $tally The yeas, the nays, and any further counts, such as abstentions, each
     *                      separated by a hyphen ("51-49", "20-19-1").
     * @return float|null Null for a tally that isn't in that form.
     */
    public static function score(string $tally): ?float
    {
        if (!preg_match('/^(\d+)-(\d+)(?:-\d+)*$/', trim($tally), $matches)) {
            return null;
        }

        $yeas = (int) $matches[1];
        $nays = (int) $matches[2];
        if ($yeas === 0 || $nays === 0) {
            return 0.0;
        }

        // The margin is rounded before it's subtracted, as it always has been, so that scores
        // already stored are unchanged.
        return round(1 - round(abs($yeas - $nays) / ($yeas + $nays), 2), 2);
    }
}
