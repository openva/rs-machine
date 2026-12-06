<?php

use PHPUnit\Framework\TestCase;
use RsMachine\CodePlacement;
use RsMachine\CodeSections;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * Where the sections that bills name sit in the structure of the Code of Virginia.
 */
class CodePlacementTest extends TestCase
{
    /** A session ID that no real session has. */
    private const SESSION_ID = 251;

    /**
     * Title 58.1, with chapters 6 (articles 1 and 2) and 7 in subtitle I, and Title 2.2, with
     * chapter 24.
     */
    private function placement(): CodePlacement
    {
        return new CodePlacement(
            [
                '58.1-600' => '58.1/I/6/1',
                '58.1-609.2' => '58.1/I/6/1',
                '58.1-609.13' => '58.1/I/6/2',
                '58.1-620' => '58.1/I/6/2',
                '58.1-701' => '58.1/I/7',
                '2.2-2400' => '2.2/24',
                '2.2-2499' => '2.2/24',
            ],
            [
                ['token' => '58.1', 'parent_token' => null, 'label' => 'title', 'identifier' => '58.1'],
                ['token' => '58.1/I', 'parent_token' => '58.1', 'label' => 'subtitle', 'identifier' => 'I'],
                ['token' => '58.1/I/6', 'parent_token' => '58.1/I', 'label' => 'chapter', 'identifier' => '6'],
                ['token' => '58.1/I/6/1', 'parent_token' => '58.1/I/6', 'label' => 'article', 'identifier' => '1'],
                ['token' => '58.1/I/6/2', 'parent_token' => '58.1/I/6', 'label' => 'article', 'identifier' => '2'],
                ['token' => '58.1/I/7', 'parent_token' => '58.1/I', 'label' => 'chapter', 'identifier' => '7'],
                ['token' => '2.2', 'parent_token' => null, 'label' => 'title', 'identifier' => '2.2'],
                ['token' => '2.2/24', 'parent_token' => '2.2', 'label' => 'chapter', 'identifier' => '24'],
            ]
        );
    }

    public function testOrdersSectionNumbersByTheirParts(): void
    {
        $order = ['58.1-609', '58.1-609.2', '58.1-609.2:1', '58.1-609.2:1.10', '58.1-609.13', '58.1-610'];
        $shuffled = array_reverse($order);
        usort($shuffled, static fn(string $a, string $b): int
            => CodePlacement::compare(CodePlacement::key($a)[1], CodePlacement::key($b)[1]));

        $this->assertSame($order, $shuffled);
        $this->assertSame(['8.9A', [503]], CodePlacement::key('8.9A-503'));
        $this->assertNull(CodePlacement::key('60-day'));
        $this->assertNull(CodePlacement::key('59.1-364of'));
    }

    public function testASectionInTheCodeIsInItsOwnUnit(): void
    {
        // Even if a clause says otherwise.
        $this->assertSame('58.1/I/6/2', $this->placement()->place('58.1-609.13', [['title', '58.1'], ['chapter', '6']]));
    }

    /**
     * Where the clause puts it, as far as that exists: a new article is in its chapter.
     */
    public function testANewSectionIsWhereItsClauseSays(): void
    {
        $placement = $this->placement();

        $this->assertSame('58.1/I/6/1', $placement->place('58.1-699.1', [['title', '58.1'], ['chapter', '6'], ['article', '1']]));
        $this->assertSame('58.1/I/6', $placement->place('58.1-699.1', [['title', '58.1'], ['chapter', '6'], ['article', '9']]));
        // A new chapter, in the title, though the section before it is in chapter 24.
        $this->assertSame('2.2', $placement->place('2.2-2499.1', [['title', '2.2']]));
        // "In Article 2 of Chapter 6", without the title, is in the section's.
        $this->assertSame('58.1/I/6/2', $placement->place('58.1-699.1', [['chapter', '6'], ['article', '2']]));
    }

    /**
     * Otherwise, with the section before it, or the one after, if it's first, or if its number is
     * more like the one after's.
     */
    public function testANewSectionIsWithItsNeighbor(): void
    {
        $placement = $this->placement();

        $this->assertSame('58.1/I/6/1', $placement->place('58.1-609.3'));
        $this->assertSame('58.1/I/6/2', $placement->place('58.1-609.14'));
        $this->assertSame('58.1/I/6/2', $placement->place('58.1-621'));
        // The start of chapter 7.
        $this->assertSame('58.1/I/7', $placement->place('58.1-700'));
        $this->assertSame('58.1/I/7', $placement->place('58.1-800'));
        $this->assertSame('58.1/I/6/1', $placement->place('58.1-1'));
        // A clause naming a title that doesn't exist.
        $this->assertSame('58.1/I/6/1', $placement->place('58.1-609.3', [['title', '99']]));
    }

    public function testWhatCantBePlaced(): void
    {
        $placement = $this->placement();

        $this->assertNull($placement->place('60-day'));
        $this->assertNull($placement->place('99-1'));
    }

    public function testReadsWhereClausesPutNewSections(): void
    {
        $html = '<p>1. That § 58.1-600 of the Code of Virginia is amended and reenacted and that the Code of'
            . ' Virginia is amended by adding in Article 2 of Chapter 6 of Title 58.1 a section numbered'
            . ' <a href="https://law.lis.virginia.gov/vacode/58.1-609.14/">58.1-609.14</a>, by adding in Title 2.2'
            . ' a chapter numbered 24.1, consisting of sections numbered 2.2-2499.1 through 2.2-2499.3, by adding'
            . ' in Subtitle III of Title 23.1 a chapter numbered 10.1, consisting of a section numbered'
            . ' 23.1-1010.1, and by adding a section numbered 58.1-620.1 as follows:</p>'
            . '<p>§ 58.1-609.14. Exemptions. As in § 58.1-602…</p>';

        $this->assertSame([
            '58.1-609.14' => [['title', '58.1'], ['chapter', '6'], ['article', '2']],
            '2.2-2499.1' => [['title', '2.2']],
            '2.2-2499.2' => [['title', '2.2']],
            '2.2-2499.3' => [['title', '2.2']],
            '23.1-1010.1' => [['title', '23.1'], ['subtitle', 'III']],
        ], CodeSections::containers($html));
    }

    public function testReadsAPlaceWithoutATitle(): void
    {
        $html = '<p>1. That the Code of Virginia is amended by adding in Article 2 of Chapter 6 a section'
            . ' numbered 58.1-609.14 as follows:</p>';

        $this->assertSame(['58.1-609.14' => [['chapter', '6'], ['article', '2']]], CodeSections::containers($html));
    }

    /**
     * CodeSections stores where each section is, and CodePlacement places what it couldn't, once
     * the Code has it.
     */
    public function testStoresAndUpdatesPlaces(): void
    {
        $dbh = $this->database();
        try {
            $this->loadCode($dbh, ['1-200' => '1/2.1']);
            $bill = $this->insertBill($dbh);
            $this->insertText($dbh, $bill, '<p>1. That § 1-200 of the Code of Virginia is amended and that the'
                . ' Code of Virginia is amended by adding in Chapter 2.1 of Title 1 a section numbered 1-200.1,'
                . ' and by adding in Title 99 a chapter numbered 1, consisting of a section numbered 99-1, as'
                . ' follows:</p>');

            CodeSections::update($dbh, self::SESSION_ID, [], 10);
            $this->assertSame(['1-200' => '1/2.1', '1-200.1' => '1/2.1', '99-1' => null], $this->stored($dbh, $bill));

            // Nothing more to place, until Title 99 is in the Code, and the units change.
            $this->assertSame(['placed' => 0, 'unplaced' => 1], CodePlacement::update($dbh, self::SESSION_ID));

            $this->loadCode($dbh, ['1-200' => '1/2.1/A', '1-200.1' => '1/2.1/A', '99-1' => '99/1']);
            $this->assertSame(['placed' => 3, 'unplaced' => 0], CodePlacement::update($dbh, self::SESSION_ID));
            $this->assertSame(['1-200' => '1/2.1/A', '1-200.1' => '1/2.1/A', '99-1' => '99/1'], $this->stored($dbh, $bill));
        } finally {
            $this->cleanUp($dbh);
        }
    }

    private function database(): PDO
    {
        $dbh = @(new Database())->connect();
        if (!($dbh instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // The test database is built from richmondsunlight.com's deploy branch, which may not have
        // the column yet.
        if ($dbh->query("SHOW COLUMNS FROM bills_section_numbers LIKE 'structure_token'")->fetchColumn() === false) {
            $this->markTestSkipped('The test database has no bills_section_numbers.structure_token');
        }
        if ((int) $dbh->query('SELECT COUNT(*) FROM code_sections')->fetchColumn() > 0) {
            $this->markTestSkipped('The test database has the Code in it, which this would replace');
        }
        $this->cleanUp($dbh);

        return $dbh;
    }

    /**
     * Sections, and their units, which are in titles and chapters named by their tokens.
     *
     * @param array<string, string> $sections Section number => its unit's token.
     */
    private function loadCode(PDO $dbh, array $sections): void
    {
        $dbh->exec('DELETE FROM code_sections');
        $dbh->exec('DELETE FROM code_structure');

        $units = [];
        foreach ($sections as $token) {
            $parts = explode('/', $token);
            foreach ($parts as $depth => $identifier) {
                $path = implode('/', array_slice($parts, 0, $depth + 1));
                $units[$path] = [$path, $depth === 0 ? null : implode('/', array_slice($parts, 0, $depth)),
                    ['title', 'chapter', 'article'][$depth], $identifier, $depth + 1];
            }
        }
        $unit = $dbh->prepare('INSERT INTO code_structure (token, parent_token, label, identifier, depth)
            VALUES (?, ?, ?, ?, ?)');
        foreach ($units as $row) {
            $unit->execute($row);
        }

        $section = $dbh->prepare('INSERT INTO code_sections (section_number, catch_line, structure_token)
            VALUES (?, "", ?)');
        foreach ($sections as $number => $token) {
            $section->execute([$number, $token]);
        }
    }

    private function insertBill(PDO $dbh): int
    {
        $dbh->prepare('INSERT INTO bills (number, session_id, chamber, chief_patron_id, date_created)
            VALUES ("hb1", :session_id, "house", 1, NOW())')->execute([':session_id' => self::SESSION_ID]);

        return (int) $dbh->lastInsertId();
    }

    private function insertText(PDO $dbh, int $bill, string $text): void
    {
        $dbh->prepare('INSERT INTO bills_full_text (bill_id, number, session_id, date_introduced, text, date_created)
            VALUES (:bill_id, "HB1", :session_id, "2099-01-10", :text, NOW())')
            ->execute([':bill_id' => $bill, ':session_id' => self::SESSION_ID, ':text' => $text]);
    }

    /** @return array<string, ?string> Section number => its unit's token. */
    private function stored(PDO $dbh, int $bill): array
    {
        return $dbh->query('SELECT section_number, structure_token FROM bills_section_numbers
            WHERE bill_id = ' . $bill . ' ORDER BY section_number')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function cleanUp(PDO $dbh): void
    {
        $dbh->exec('DELETE n FROM bills_section_numbers n JOIN bills b ON b.id = n.bill_id
            WHERE b.session_id = ' . self::SESSION_ID);
        $dbh->exec('DELETE FROM bills_full_text WHERE session_id = ' . self::SESSION_ID);
        $dbh->exec('DELETE FROM bills WHERE session_id = ' . self::SESSION_ID);
        $dbh->exec('DELETE FROM code_sections');
        $dbh->exec('DELETE FROM code_structure');
    }
}
