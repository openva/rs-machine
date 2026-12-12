<?php

use PHPUnit\Framework\TestCase;
use RsMachine\StatusTranslation;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * StatusTranslation::apply(), which translates a session's history entries and sets its bills'
 * statuses, here with SB382 (2026)'s history, abridged.
 */
class StatusTranslationApplyTest extends TestCase
{
    private const int SESSION_ID = 249;

    private PDO $dbh;
    private int $bill;

    protected function setUp(): void
    {
        $dbh = @new Database()->connect();
        if (!($dbh instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dbh = $dbh;
        $this->cleanUp();

        $dbh->exec('INSERT INTO bills (number, session_id, chamber, chief_patron_id, date_created)
            VALUES ("sb382", ' . self::SESSION_ID . ', "senate", 1, NOW())');
        $this->bill = (int) $dbh->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->dbh)) {
            $this->cleanUp();
        }
    }

    public function testAFailedMotionIsNotTranslated(): void
    {
        $this->entry('2026-02-09 00:00:00', 'Reported from Commerce and Labor with substitute and rereferred to Finance and Appropriations (9-Y 5-N)');
        $failure = $this->entry('2026-02-11 00:00:00', 'Continued to 2027 in Finance and Appropriations');
        $this->entry('2026-02-11 00:00:00', 'Reported from Finance and Appropriations with substitute (11-Y 4-N)');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertNull($this->translation($failure));
        $this->assertSame('passed committee', $this->billStatus());
    }

    /**
     * The failure was translated in an earlier run, before the committee's report arrived.
     */
    public function testAFailedMotionIsUntranslatedOnceTheReportArrives(): void
    {
        $failure = $this->entry('2026-02-11 00:00:00', 'Continued to 2027 in Finance and Appropriations');
        StatusTranslation::apply($this->dbh, self::SESSION_ID);
        $this->assertSame('failed committee', $this->billStatus());

        $this->entry('2026-02-11 00:00:00', 'Reported from Finance and Appropriations with substitute (11-Y 4-N)');
        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertNull($this->translation($failure));
        $this->assertSame('passed committee', $this->billStatus());

        // And it stays that way.
        $this->assertSame(0, StatusTranslation::apply($this->dbh, self::SESSION_ID));
    }

    public function testAFailureIsStillAFailure(): void
    {
        $this->entry('2026-02-09 00:00:00', 'Reported from Commerce and Labor with substitute and rereferred to Finance and Appropriations (9-Y 5-N)');
        $failure = $this->entry('2026-02-11 00:00:00', 'Continued to 2027 in Finance and Appropriations');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('failed committee', $this->translation($failure));
        $this->assertSame('failed committee', $this->billStatus());
    }

    /**
     * HB447 (2026), abridged: LIS dated the continuation earlier that day than the rereferral that
     * preceded it, and doubled a space in it.
     */
    public function testAContinuationSortedBeforeItsRereferralIsAFailure(): void
    {
        $this->entry('2026-02-13 14:30:00', 'Reported from Courts of Justice with substitute (13-Y 8-N)');
        $this->entry('2026-02-16 05:00:00', 'Continued  pursuant to House Rule 22 to 2027 in Courts of Justice');
        $this->entry('2026-02-16 10:31:45', 'Rereferred to Courts of Justice');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('failed committee', $this->billStatus());
    }

    /**
     * LIS gives a continued bill's new-session record its whole history, including the previous
     * session's (HB9 (2027), abridged).
     */
    public function testAContinuedBillIsInCommittee(): void
    {
        $this->entry('2025-12-19 00:00:00', 'Referred to Committee on Rules');
        $this->entry('2026-02-06 00:00:00', 'Continued to 2027 in Rules (Voice Vote)');
        $this->entry('2026-07-21 00:00:00', 'Continued from last session');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('in committee', $this->billStatus());
    }

    /**
     * SB345 (2026), in the House: the committee reported the bill, then continued it, and the
     * continuation is what happened.
     */
    public function testAFailureAfterAReportIsAFailure(): void
    {
        $this->entry('2026-03-02 14:30:00', 'Reported from Courts of Justice with substitute (Voice Vote)');
        $failure = $this->entry('2026-03-02 14:30:00', 'Continued to 2027 in Courts of Justice (Voice Vote)');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('failed committee', $this->translation($failure));
        $this->assertSame('failed committee', $this->billStatus());
    }

    /**
     * SB228 (2026): a failed motion, then the report, both at midnight.
     */
    public function testAReportAfterAFailureIsAReport(): void
    {
        $failure = $this->entry('2026-02-04 00:00:00', 'Failed to report from Courts of Justice with substitute');
        $this->entry('2026-02-04 00:00:00', 'Reported from Courts of Justice with substitute and rereferred to Finance and Appropriations');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertNull($this->translation($failure));
        $this->assertSame('passed committee', $this->billStatus());
    }

    /**
     * HB244 (2026): LIS dates the committee's action at midnight, and the referral before it at
     * 3:31 p.m.
     */
    public function testAReferralDoesNotOutrankTheCommitteesFailure(): void
    {
        $this->entry('2026-03-09 00:00:00', 'Continued to 2027 in Finance and Appropriations (10-Y 4-N)');
        $this->entry('2026-03-09 15:31:57', 'Referred to Committee on Finance and Appropriations');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('failed committee', $this->billStatus());
    }

    /**
     * HB79 (2026): the subcommittee's recommendation is dated after the committee's action.
     */
    public function testASubcommitteeDoesNotOutrankItsCommittee(): void
    {
        $this->entry('2026-01-23 00:00:00', 'Assigned HGL sub: Housing/Consumer Protection');
        $this->entry('2026-02-12 12:30:00', 'Continued to 2027 in General Laws (Voice Vote)');
        $this->entry('2026-02-12 13:30:00', 'Subcommittee recommends continuing to 2027 (Voice Vote)');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('failed committee', $this->billStatus());
    }

    /**
     * HB1372 (2026): reported, then assigned to a subcommittee of the committee it was referred to.
     */
    public function testASubcommitteeAssignmentAfterAReportCounts(): void
    {
        $this->entry('2026-02-12 12:30:00', 'Reported from Labor and Commerce with substitute and referred to Appropriations (13-Y 7-N)');
        $this->entry('2026-02-12 13:00:00', 'Subcommittee recommends reporting with substitute and referring to Appropriations (5-Y 2-N)');
        $this->entry('2026-02-13 00:00:00', 'Assigned HAPP sub: Commerce Agriculture & Natural Resources');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('in subcommittee', $this->billStatus());
    }

    /**
     * SB521 (2026) and SB1000 (2019): assigned to a subcommittee after a committee failed them.
     */
    public function testASubcommitteeAssignmentAfterAFailureDoesNotCount(): void
    {
        $this->entry('2026-02-03 00:00:00', 'Continued to 2027 in Agriculture, Conservation and Natural Resources (12-Y 2-N)');
        $this->entry('2026-02-03 16:30:00', 'Assigned HACNR sub: Water Usage');
        $this->entry('2026-05-29 00:00:00', 'Assigned App. sub: Health & Human Resources');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('failed committee', $this->billStatus());
    }

    /**
     * HB1779 (2019), approved by the governor, and assigned to a subcommittee three years later.
     */
    public function testASubcommitteeAssignmentAfterEnactmentDoesNotCount(): void
    {
        $this->entry('2019-02-27 00:00:00', 'Approved by Governor-Chapter 152 (effective 7/1/19)');
        $this->entry('2022-04-20 00:00:00', 'Assigned ACNR sub: Subcommittee #1');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('signed by governor', $this->billStatus());
    }

    /**
     * The importer before StatusTranslation translated "Bill text as passed Senate and House",
     * which was sometimes reprinted after a bill became law, as "passed senate" (SB200, 2006).
     */
    public function testAStoredTranslationThatTheRulesDisagreeWithIsReplaced(): void
    {
        $this->entry('2006-04-19 00:00:00', 'Enacted, Chapter 898 (effective 7/1/06)');
        $reprint = $this->entry('2006-05-11 00:00:00', 'Bill text as passed Senate and House reprinted (SB200ER2)');
        $assigned = $this->entry('2006-01-20 00:00:00', 'Assigned Courts sub: Criminal Law');
        $this->dbh->exec("UPDATE bills_status SET translation = 'passed senate' WHERE id = " . $reprint);
        $this->dbh->exec("UPDATE bills_status SET translation = 'assigned to subcommittee' WHERE id = " . $assigned);

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertNull($this->translation($reprint));
        $this->assertSame('in subcommittee', $this->translation($assigned));
        $this->assertSame('enacted', $this->billStatus());
    }

    /**
     * HB919 (2026), rereferred on the floor, then continued under House Rule 22.
     */
    public function testARereferralDoesNotOutrankTheCommitteesFailure(): void
    {
        $this->entry('2026-02-16 05:00:00', 'Continued pursuant to House Rule 22 to 2027 in Finance');
        $this->entry('2026-02-16 14:00:02', 'Rereferred to Finance');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('failed committee', $this->billStatus());
    }

    /**
     * A chamber can rerefer a bill to the committee that just reported it, and a failure in one
     * committee says nothing of a referral to another.
     */
    public function testAReferralAfterAnythingElseCounts(): void
    {
        $this->entry('2026-02-16 00:00:00', 'Reported from Finance with substitute (14-Y 7-N)');
        $this->entry('2026-02-16 14:00:02', 'Rereferred to Finance');
        StatusTranslation::apply($this->dbh, self::SESSION_ID);
        $this->assertSame('in committee', $this->billStatus());

        $this->entry('2026-02-17 00:00:00', 'Left in Finance');
        $this->entry('2026-02-17 14:00:00', 'Referred to Committee on Appropriations');
        StatusTranslation::apply($this->dbh, self::SESSION_ID);
        $this->assertSame('in committee', $this->billStatus());
    }

    /**
     * SB342 (2026), whose only record of becoming law is its chapter.
     */
    public function testAChapterEnactsABill(): void
    {
        $this->entry('2026-03-12 00:00:00', 'Signed by President');
        $this->entry('2026-04-22 00:00:00', 'Assigned Chapter 980 (effective 7/1/2026)');
        $this->entry('2026-04-22 17:33:06', 'Passed in enrolled form (73-Y 25-N 0-A)');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('enacted', $this->billStatus());
    }

    public function testAChapterDoesNotOutrankTheGovernorsSignature(): void
    {
        $this->entry('2026-03-12 00:00:00', 'Signed by President');
        $this->entry('2026-04-13 00:00:00', 'Approved by Governor-Chapter 974 (effective 7/1/2026)');
        $this->entry('2026-04-13 04:00:00', 'Assigned Chapter 974 (Effective  7/1/2026)');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('signed by governor', $this->billStatus());
    }

    /**
     * SB643 (2026).
     */
    public function testDifferentConferenceReportsFailABill(): void
    {
        $this->entry('2026-03-04 00:00:00', 'Passed House with substitute (61-Y 37-N 0-A)');
        $this->entry('2026-03-14 00:00:00', 'Different conference report agreed to by each chamber (failed)');
        $this->entry('2026-03-14 12:00:00', 'Conference report agreed to by Senate (21-Y 18-N 0-A)');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame('failed', $this->billStatus());
    }

    public function testABillWithNothingTranslatedIsIntroduced(): void
    {
        $this->entry('2026-01-14 00:00:00', 'Impact statement from DPB (SB382)');

        StatusTranslation::apply($this->dbh, self::SESSION_ID);
        $this->assertSame('introduced', $this->billStatus());

        // And it stays that way.
        StatusTranslation::apply($this->dbh, self::SESSION_ID);
        $this->assertSame('introduced', $this->billStatus());
    }

    /**
     * history.php translates only the bills whose history it just stored.
     */
    public function testOnlyTheBillsGivenAreTranslated(): void
    {
        $this->dbh->exec('INSERT INTO bills (number, session_id, chamber, chief_patron_id, date_created)
            VALUES ("sb383", ' . self::SESSION_ID . ', "senate", 1, NOW())');
        $other = (int) $this->dbh->lastInsertId();
        $this->entry('2026-02-03 00:00:00', 'Left in Finance');
        $otherEntry = $this->entry('2026-02-03 00:00:00', 'Left in Finance', $other);

        $this->assertSame(1, StatusTranslation::apply($this->dbh, self::SESSION_ID, [$this->bill]));
        StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID, true, null, [$this->bill]);

        $this->assertSame('failed committee', $this->billStatus());
        $this->assertSame('failed', $this->outcome());
        $this->assertNull($this->translation($otherEntry));
        $this->assertNull($this->billStatus($other));
        $this->assertNull($this->outcome($other));
    }

    public function testNoBillsMeansNothingIsTranslated(): void
    {
        $this->entry('2026-02-03 00:00:00', 'Left in Finance');
        $this->dbh->exec('UPDATE bills SET status = "failed committee" WHERE id = ' . $this->bill);

        $this->assertSame(0, StatusTranslation::apply($this->dbh, self::SESSION_ID, []));
        $this->assertSame(0, StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID, true, null, []));
        $this->assertNull($this->outcome());
    }

    public function testOutcomesFollowStatuses(): void
    {
        $this->entry('2026-02-03 00:00:00', 'Continued to 2027 in Agriculture, Conservation and Natural Resources (12-Y 2-N)');
        StatusTranslation::apply($this->dbh, self::SESSION_ID);

        $this->assertSame(1, StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID));
        $this->assertSame('failed', $this->outcome());
        $this->assertSame(0, StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID));
    }

    public function testAFailedOutcomeIsClearedOnlyIfAsked(): void
    {
        $this->dbh->exec('UPDATE bills SET status = "in committee", outcome = "failed" WHERE id = ' . $this->bill);

        StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID, false);
        $this->assertSame('failed', $this->outcome());

        StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID);
        $this->assertNull($this->outcome());
    }

    public function testABillStillIntroducedFailsOnceTheSessionAdjourns(): void
    {
        $this->session('2026-03-14');
        $this->dbh->exec('UPDATE bills SET status = "introduced" WHERE id = ' . $this->bill);

        StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID, true, new DateTimeImmutable('2026-03-14'));
        $this->assertNull($this->outcome());

        StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID, true, new DateTimeImmutable('2026-03-15'));
        $this->assertSame('failed', $this->outcome());

        // And it isn't cleared on the next run.
        $this->assertSame(
            0,
            StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID, true, new DateTimeImmutable('2026-03-16'))
        );
        $this->assertSame('failed', $this->outcome());
    }

    public function testABillStillIntroducedHasNotFailedWhileTheSessionContinues(): void
    {
        // A session with no adjournment date, like a special session that hasn't adjourned.
        $this->session(null);
        $this->dbh->exec('UPDATE bills SET status = "introduced", outcome = "failed" WHERE id = ' . $this->bill);

        StatusTranslation::setOutcomes($this->dbh, self::SESSION_ID);

        $this->assertNull($this->outcome());
    }

    private function session(?string $date_ended): void
    {
        $this->dbh->prepare('INSERT INTO sessions (id, year, date_started, date_ended, notes, date_created)
            VALUES (:id, 2026, "2026-01-14", :date_ended, "", NOW())')
            ->execute([':id' => self::SESSION_ID, ':date_ended' => $date_ended]);
    }

    private function outcome(?int $bill = null): ?string
    {
        $outcome = $this->dbh->query('SELECT outcome FROM bills WHERE id = ' . ($bill ?? $this->bill))->fetchColumn();

        return $outcome === null ? null : (string) $outcome;
    }

    private function entry(string $date, string $status, ?int $bill = null): int
    {
        $this->dbh->prepare('INSERT INTO bills_status (bill_id, session_id, status, date, date_created)
            VALUES (:bill_id, :session_id, :status, :date, NOW())')
            ->execute([':bill_id' => $bill ?? $this->bill, ':session_id' => self::SESSION_ID, ':status' => $status, ':date' => $date]);

        return (int) $this->dbh->lastInsertId();
    }

    private function translation(int $id): ?string
    {
        $translation = $this->dbh->query('SELECT translation FROM bills_status WHERE id = ' . $id)->fetchColumn();

        return $translation === null ? null : (string) $translation;
    }

    private function billStatus(?int $bill = null): ?string
    {
        $status = $this->dbh->query('SELECT status FROM bills WHERE id = ' . ($bill ?? $this->bill))->fetchColumn();

        return $status === null ? null : (string) $status;
    }

    private function cleanUp(): void
    {
        $this->dbh->exec('DELETE FROM bills_status WHERE session_id = ' . self::SESSION_ID);
        $this->dbh->exec('DELETE FROM bills WHERE session_id = ' . self::SESSION_ID);
        $this->dbh->exec('DELETE FROM sessions WHERE id = ' . self::SESSION_ID);
    }
}
