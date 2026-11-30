<?php

use PHPUnit\Framework\TestCase;
use RsMachine\BillTextRepair;

/**
 * Repairing bill text that Import::sanitize_bill_text() stored before it understood LIS's text of
 * 2025 on.
 */
class BillTextRepairTest extends TestCase
{
    /**
     * HB1 of 2026 as it was stored, and as the fixed sanitize_bill_text() makes it from LIS's text
     * (data/bills/HB1_text.json).
     */
    public function testRepairsWhatWasStored(): void
    {
        $stored = file_get_contents(__DIR__ . '/data/bills/HB1_stored.html');
        $repaired = file_get_contents(__DIR__ . '/data/bills/HB1_repaired.html');

        $this->assertSame($repaired, BillTextRepair::repair($stored));
    }

    public function testRepairedTextIsUnchanged(): void
    {
        $repaired = file_get_contents(__DIR__ . '/data/bills/HB1_repaired.html');

        $this->assertSame($repaired, BillTextRepair::repair($repaired));
    }

    /**
     * Text stored from LIS's earlier text (2024), which sanitize_bill_text() read correctly, but
     * for other italics.
     */
    public function testEarlierTextKeepsItsInsertions(): void
    {
        $text = "<p class=enactstm>Be it enacted by the General Assembly of Virginia:</p>\n"
            . '<p class=section>A. <ins>New words</ins> and <s>old ones</s>.</p>';

        $this->assertSame($text, BillTextRepair::repair($text));
        $this->assertSame('<p>See <em>Smith v. Jones</em>.</p><p>Next</p>',
            BillTextRepair::repair('<p>See <em>Smith v. Jones</ins>.</p><p>Next</p>'));
    }

    public function testItalicsAreClosedAsItalics(): void
    {
        $this->assertSame(
            '<p>A. <ins>New</ins>, <em>stressed</em>, and <ins>new again</ins>.</p>',
            BillTextRepair::repair('<p>A. <em class="new">New</ins>, <em>stressed</ins>, and <em class="new">new again</ins>.</p>')
        );
    }

    public function testNestedItalicsAreClosedInOrder(): void
    {
        $this->assertSame(
            '<p><ins>The <em>Code</em> of Virginia</ins></p>',
            BillTextRepair::repair('<p><em class="new">The <em>Code</ins> of Virginia</ins></p>')
        );
    }

    public function testAResolutionBeginsWithItsFirstWhereas(): void
    {
        $this->assertSame(
            "<p class=\"whereas\">WHEREAS Jane Doe has served; and</p>\n<p class=\"whereas\">RESOLVED by the House…</p>",
            BillTextRepair::repair('<p class="ldtitle">Commending Jane Doe.</p><p class="whereas">WHEREAS Jane Doe has served; '
                . 'and</p><p class="whereas">RESOLVED by the House…</p>')
        );
    }

    /**
     * Rather than lose a bill's text, text that nothing begins is kept whole.
     */
    public function testTextThatNothingBeginsIsKept(): void
    {
        $this->assertSame(
            "<p class=\"ldtitle\">A BILL to amend § 1-1.</p>\n<p>1. That…</p>",
            BillTextRepair::repair('<p class="ldtitle">A BILL to amend § 1-1.</p><p>1. That…</p>')
        );
    }
}
