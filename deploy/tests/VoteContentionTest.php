<?php

use PHPUnit\Framework\TestCase;
use RsMachine\VoteContention;

require_once __DIR__ . '/../../includes/vendor/autoload.php';

class VoteContentionTest extends TestCase
{
    public function testATallyWithoutAbstentionsIsScored(): void
    {
        // These were all scored 0.
        $this->assertSame(0.46, VoteContention::score('10-3'));
        $this->assertSame(0.98, VoteContention::score('51-49'));
    }

    public function testAbstentionsDontCount(): void
    {
        // The scores already stored for these.
        $this->assertSame(0.19, VoteContention::score('19-2-1'));
        $this->assertSame(0.97, VoteContention::score('20-19-1'));
        $this->assertSame(0.97, VoteContention::score('20-19-1-3'));
    }

    public function testAUnanimousVoteIsUncontested(): void
    {
        $this->assertSame(0.0, VoteContention::score('98-0'));
        $this->assertSame(0.0, VoteContention::score('0-12'));
        $this->assertSame(0.0, VoteContention::score('21-0-1'));
        $this->assertSame(0.0, VoteContention::score('0-0'));
    }

    public function testAnEvenSplitIsFullyContested(): void
    {
        $this->assertSame(1.0, VoteContention::score('20-20'));
        $this->assertSame(1.0, VoteContention::score('7-7-2'));
    }

    public function testATallyNotInTheExpectedFormIsNotScored(): void
    {
        $this->assertNull(VoteContention::score(''));
        $this->assertNull(VoteContention::score('51'));
        $this->assertNull(VoteContention::score('Y-N'));
    }
}
