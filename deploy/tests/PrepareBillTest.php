<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Import.php';
require_once __DIR__ . '/../../includes/class.Log.php';

/**
 * Import::prepare_bill(), which reads each row of LIS's BILLS.CSV for cron/bills.php. (BillsCsv
 * reads the fields it reads too loosely, or not at all.)
 */
class PrepareBillTest extends TestCase
{
    /** HB1 of 2020, a real row of BILLS.CSV. */
    private const string HB1 = '"HB1","Absentee voting; no excuse required.","H208","Herring","H22","Committee    Referral Pending",'
        . '"11/18/19","","","","","","","","N","N","N","N","N","N","N","N","HB1","11/18/19","","","","","","","",'
        . '"","","","H2201","","","","","11/18/19","H2201"';

    private function prepare(array $row)
    {
        return new Import(new class extends Log {
            public function put($message, $level = 3)
            {
                return true;
            }
        })->prepare_bill($row);
    }

    /**
     * HB1, with some of its columns changed.
     *
     * @param array<int,string> $columns Column number => its value.
     */
    private function row(array $columns = []): array
    {
        return array_replace(str_getcsv(self::HB1, ',', '"', escape: '\\'), $columns);
    }

    public function testReadsTheRow(): void
    {
        $bill = $this->prepare($this->row());

        $this->assertSame('hb1', $bill['number']);
        $this->assertSame('house', $bill['chamber']);
        $this->assertSame('Absentee voting; no excuse required.', $bill['catch_line']);
        $this->assertSame(208, $bill['chief_patron_id']);
        $this->assertSame('Herring', $bill['chief_patron']);
        $this->assertSame('2019-11-18', date('Y-m-d', $bill['last_house_date']));
        $this->assertSame(0, $bill['last_senate_date']);
        $this->assertSame('22', $bill['last_committee']);
        $this->assertSame('house', $bill['last_committee_chamber']);
        $this->assertSame('in committee', $bill['status']);
        $this->assertSame([['number' => 'HB1', 'date' => '2019-11-18']], $bill['text']);
    }

    /**
     * LIS pads some columns with spaces (as in the fixture's HB9).
     */
    public function testTrimsPadding(): void
    {
        $bill = $this->prepare($this->row([0 => 'SB9 ', 1 => 'Animal control officers; training.        ',
            22 => 'SB9       ', 24 => 'SB9S1     ', 25 => '1/20/2020']));

        $this->assertSame('sb9', $bill['number']);
        $this->assertSame('senate', $bill['chamber']);
        $this->assertSame('Animal control officers; training.', $bill['catch_line']);
        $this->assertSame([['number' => 'SB9', 'date' => '2019-11-18'], ['number' => 'SB9S1', 'date' => '2020-01-20']],
            $bill['text']);
    }

    /**
     * The last committee is the one in the chamber where something happened most recently.
     */
    public function testTheLastCommitteeIsTheMostRecentChambers(): void
    {
        $bill = $this->prepare($this->row([7 => 'S05', 9 => '2/10/2020']));

        $this->assertSame('05', $bill['last_committee']);
        $this->assertSame('senate', $bill['last_committee_chamber']);
    }

    /**
     * Columns 15–21: passed the House, passed the Senate, passed, failed, carried over, approved,
     * vetoed. The furthest a bill got is its status.
     */
    #[DataProvider('statuses')]
    public function testTheStatusIsTheFurthestTheBillGot(array $flags, string $status): void
    {
        $columns = array_fill(15, 7, 'N');
        foreach ($flags as $column) {
            $columns[$column] = 'Y';
        }

        $this->assertSame($status, $this->prepare($this->row($columns + [9 => '2/10/2020']))['status']);
    }

    public static function statuses(): array
    {
        return [
            'approved' => [[15, 16, 17, 20], 'approved'],
            'vetoed' => [[15, 16, 17, 21], 'vetoed'],
            'carried over' => [[19], 'continued'],
            'failed' => [[15, 18], 'failed'],
            'passed' => [[15, 16, 17], 'passed'],
            'passed the Senate' => [[15, 16], 'passed senate'],
            'passed the House' => [[15], 'passed house'],
            'in committee' => [[], 'in committee'],
        ];
    }

    public function testABillInNoCommitteeIsIntroduced(): void
    {
        $this->assertSame('introduced', $this->prepare($this->row([4 => '', 6 => '']))['status']);
    }

    /**
     * The catch line is read as Windows-1252, and stored as plain text: markup is removed, and an
     * ampersand is left as it is.
     */
    public function testTheCatchLineIsCleaned(): void
    {
        $bill = $this->prepare($this->row([1 => "Governor\x92s powers & duties; <script>alert(1)</script><b>limits</b>."]));

        $this->assertSame('Governor’s powers & duties; limits.', $bill['catch_line']);
    }

    public function testAnEmptyRowIsNoBill(): void
    {
        $this->assertFalse($this->prepare([]));
    }
}
