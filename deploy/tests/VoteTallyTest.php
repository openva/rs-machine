<?php

use PHPUnit\Framework\TestCase;
use RsMachine\VoteTally;

require_once __DIR__ . '/../../includes/vendor/autoload.php';

class VoteTallyTest extends TestCase
{
    /**
     * A vote as LIS's Vote API gives it, with only the fields VoteTally reads.
     *
     * @param list<string|null> $responses Each member's ResponseCode; null for a member without one.
     */
    private static function vote(string $tally, ?string $pass_fail, array $responses, bool $voice = false): array
    {
        $members = [];
        foreach ($responses as $i => $response) {
            $member = ['MemberNumber' => 'S' . str_pad((string) ($i + 100), 4, '0', STR_PAD_LEFT)];
            if ($response !== null) {
                $member['ResponseCode'] = $response;
            }
            $members[] = $member;
        }

        return ['VoteTally' => $tally, 'PassFail' => $pass_fail, 'IsVoice' => $voice, 'VoteMember' => $members];
    }

    public function testThoseNotVotingAreCountedAndAbstentionsAreNot(): void
    {
        // As tallies from LIS's CSV were, through 2024.
        $vote = self::vote('(8-Y 3-N 2-A)', 'P', [...array_fill(0, 8, 'Y'), 'N', 'N', 'N', 'A', 'A', 'X']);
        $this->assertSame(['tally' => '8-3-1', 'total' => 12, 'outcome' => 'pass'], VoteTally::fromLis($vote));
    }

    public function testATallyWithoutThoseNotVotingHasTwoParts(): void
    {
        $vote = self::vote('(14-Y 0-N)', 'P', array_fill(0, 14, 'Y'));
        $this->assertSame(['tally' => '14-0', 'total' => 14, 'outcome' => 'pass'], VoteTally::fromLis($vote));
    }

    public function testTheYeasAndNaysAreLisTallys(): void
    {
        // Vote 291424: LIS's list of members omitted a yea.
        $vote = self::vote('(98-Y 0-N 0-A)', 'P', [...array_fill(0, 97, 'Y'), 'X', 'X']);
        $this->assertSame(['tally' => '98-0-2', 'total' => 100, 'outcome' => 'pass'], VoteTally::fromLis($vote));
    }

    public function testTheOutcomeIsLiss(): void
    {
        // A majority that wasn't enough.
        $this->assertSame('fail', VoteTally::fromLis(self::vote('(22-Y 18-N)', 'F', []))['outcome']);
        // A tie that passed.
        $this->assertSame('pass', VoteTally::fromLis(self::vote('(20-Y 20-N)', 'P', []))['outcome']);
    }

    public function testWithoutLissOutcomeAMajorityPasses(): void
    {
        $this->assertSame('pass', VoteTally::fromLis(self::vote('(6-Y 5-N)', null, []))['outcome']);
        $this->assertSame('fail', VoteTally::fromLis(self::vote('(5-Y 5-N)', null, []))['outcome']);
    }

    public function testAMemberWithoutAResponseIsntCounted(): void
    {
        $vote = self::vote('(10-Y 0-N)', 'P', [...array_fill(0, 10, 'Y'), null]);
        $this->assertSame(['tally' => '10-0', 'total' => 10, 'outcome' => 'pass'], VoteTally::fromLis($vote));
    }

    public function testVoiceVotesAndQuorumCallsHaveNoTally(): void
    {
        // Vote 291904: LIS lists every member of a voice vote as not voting.
        $this->assertNull(VoteTally::fromLis(self::vote('(Voice Vote)', 'P', array_fill(0, 40, 'X'), true)));
        $this->assertNull(VoteTally::fromLis(self::vote('quorum present', 'P', array_fill(0, 40, 'Y'))));
    }
}
