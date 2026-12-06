<?php

use PHPUnit\Framework\TestCase;
use RsMachine\CodeStructure;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

/**
 * The structure of the Code of Virginia, as read from vacode.org's bulk download, and stored.
 */
class CodeStructureTest extends TestCase
{
    private ?string $zip = null;

    protected function tearDown(): void
    {
        if ($this->zip !== null) {
            @unlink($this->zip);
        }
    }

    public function testReadsTheUnitsThatContainASection(): void
    {
        [$units, $section] = CodeStructure::fromLaw($this->law('23.1-1004', 'Management agreement', [
            // vacode.org lists them deepest first.
            $this->unit(4, 3, 'article', '4', 'Restructured Financial and Administrative Authority', 4, '23.1/III/10/4'),
            $this->unit(3, 2, 'chapter', '10', 'Restructured Higher Education Operations Act', 3, '23.1/III/10'),
            $this->unit(2, 1, 'subtitle', 'III', 'Management and Financing', 2, '23.1/III'),
            $this->unit(1, null, 'title', '23.1', 'Institutions of Higher Education', 1, '23.1'),
        ]));

        $this->assertSame([
            'section_number'  => '23.1-1004',
            'catch_line'      => 'Management agreement',
            'structure_token' => '23.1/III/10/4',
            'title_token'     => '23.1',
            'chapter_token'   => '23.1/III/10',
        ], $section);

        $this->assertSame(['23.1/III/10/4', '23.1/III/10', '23.1/III', '23.1'], array_map('strval', array_keys($units)));
        $this->assertSame([
            'token'        => '23.1/III/10',
            'parent_token' => '23.1/III',
            'label'        => 'chapter',
            'identifier'   => '10',
            'name'         => 'Restructured Higher Education Operations Act',
            'depth'        => 3,
            'order_by'     => 3,
        ], $units['23.1/III/10']);
        $this->assertNull($units['23.1']['parent_token']);
    }

    /**
     * Some sections are in no chapter, and some titles' tokens look like numbers, which PHP would
     * otherwise turn into integers.
     */
    public function testASectionInNoChapterOfANumberedTitle(): void
    {
        [, $section] = CodeStructure::fromLaw($this->law('55-1', 'Example', [
            $this->unit(1, null, 'title', '55', 'Property and Conveyances', 1, '55'),
            $this->unit(2, 1, 'part', 'A', 'A Part', 2, '55/A'),
        ]));

        $this->assertSame('55/A', $section['structure_token']);
        $this->assertSame('55', $section['title_token']);
        $this->assertNull($section['chapter_token']);
    }

    public function testReadsADownload(): void
    {
        $title = $this->unit(1, null, 'title', '1', 'General Provisions', 1, '1');
        $chapter = $this->unit(2, 1, 'chapter', '2.1', 'Common Law and Rules of Construction', 1, '1/2.1');

        $this->zip([
            '1-200.json' => $this->law('1-200', 'The common law', [$chapter, $title], ['1-201', '1-201', '1-200']),
            // A section that cites nothing has false, not an empty list.
            '1-201.json' => ['refers_to' => false] + $this->law('1-201', 'Rules of construction', [$title, $chapter]),
            'README.txt' => 'Not a law.',
        ]);

        $code = CodeStructure::read($this->zip);

        // Each unit once, though both sections are in both.
        $this->assertEqualsCanonicalizing(['1', '1/2.1'], array_map('strval', array_keys($code['structure'])));
        $this->assertSame(['1-200', '1-201'], array_column($code['sections'], 'section_number'));
        // Cited once each, and never itself.
        $this->assertSame([['1-200', '1-201']], $code['references']);
    }

    /**
     * Cloudflare's "Just a moment..." page, which a server can't get past.
     */
    public function testExplainsACloudflareChallenge(): void
    {
        $message = CodeStructure::refusal(403, ['cf-mitigated' => 'challenge', 'cf-ray' => '8f1a2b3c4d5e6f70-IAD'],
            CodeStructure::URL);

        $this->assertStringContainsString('Cloudflare challenged the download of ' . CodeStructure::URL, $message);
        $this->assertStringContainsString('Ray ID 8f1a2b3c4d5e6f70-IAD', $message);
        $this->assertStringContainsString('Security Events', $message);
        $this->assertStringContainsString('Bot Fight Mode', $message);
    }

    public function testExplainsOtherCloudflareMitigations(): void
    {
        $message = CodeStructure::refusal(403, ['cf-mitigated' => 'block'], CodeStructure::URL);

        $this->assertStringContainsString('Cloudflare stopped the download', $message);
        $this->assertStringContainsString('cf-mitigated: block', $message);
        $this->assertStringNotContainsString('Bot Fight Mode', $message);
    }

    /**
     * A 403 that Cloudflare didn't cause came from vacode.org's own server.
     */
    public function testExplainsARefusalByTheServer(): void
    {
        $message = CodeStructure::refusal(403, ['cf-ray' => '8f1a2b3c4d5e6f70-IAD'], CodeStructure::URL);

        $this->assertStringContainsString('vacode.org refused the download', $message);
        $this->assertStringContainsString('HTTP 403, Ray ID 8f1a2b3c4d5e6f70-IAD', $message);
        $this->assertStringNotContainsString('challenged', $message);
    }

    public function testReportsOtherStatuses(): void
    {
        $this->assertSame(
            'vacode.org answered HTTP 404 for ' . CodeStructure::URL . ', so the Code\'s structure wasn\'t updated.',
            CodeStructure::refusal(404, [], CodeStructure::URL)
        );
    }

    /**
     * A real download of a file that isn't there, which vacode.org redirects to a page.
     */
    public function testADownloadOfSomethingElseSaysWhat(): void
    {
        $this->zip = tempnam(sys_get_temp_dir(), 'code-json-test-');

        $message = null;
        try {
            CodeStructure::download($this->zip, 'https://vacode.org/downloads/current/no-such-file.zip');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        $this->assertNotNull($message, 'A download that isn\'t there should have failed.');
        if (str_starts_with($message, 'Unable to download')) {
            $this->markTestSkipped('vacode.org can\'t be reached: ' . $message);
        }
        $this->assertMatchesRegularExpression('/rather than a zip file|HTTP \d{3}/', $message);
    }

    public function testAFileThatIsntAZipIsAnError(): void
    {
        $this->zip = tempnam(sys_get_temp_dir(), 'code-json-test-');
        file_put_contents($this->zip, '<html>Not found</html>');

        $this->expectException(RuntimeException::class);
        CodeStructure::read($this->zip);
    }

    /**
     * This empties the three tables, which hold nothing else in the test database.
     */
    public function testReplacesTheTables(): void
    {
        $dbh = $this->database();

        CodeStructure::replace($dbh, $this->code('1-100', 'An old section'));
        $counts = CodeStructure::replace($dbh, $this->code('1-200', 'The common law'));

        $this->assertSame(['units' => 2, 'sections' => 1, 'references' => 1], $counts);
        $this->assertSame(
            [['1-200', 'The common law', '1/2.1', '1', '1/2.1']],
            $dbh->query('SELECT section_number, catch_line, structure_token, title_token, chapter_token
                FROM code_sections')->fetchAll(PDO::FETCH_NUM)
        );
        $this->assertSame(
            [['1', null, 'title', '1', 'General Provisions', 1, 1], ['1/2.1', '1', 'chapter', '2.1', 'Rules', 2, 1]],
            $dbh->query('SELECT token, parent_token, label, identifier, name, depth, order_by
                FROM code_structure ORDER BY token')->fetchAll(PDO::FETCH_NUM)
        );
        $this->assertSame(
            [['1-200', '1-201']],
            $dbh->query('SELECT section_number, cites FROM code_references')->fetchAll(PDO::FETCH_NUM)
        );

        $dbh->exec('DELETE FROM code_structure');
        $dbh->exec('DELETE FROM code_sections');
        $dbh->exec('DELETE FROM code_references');
    }

    /**
     * If anything fails, the tables keep what they had.
     */
    public function testAFailedReplacementChangesNothing(): void
    {
        $dbh = $this->database();
        CodeStructure::replace($dbh, $this->code('1-200', 'The common law'));

        $broken = $this->code('1-300', 'A section');
        $broken['sections'][] = $broken['sections'][0];

        try {
            CodeStructure::replace($dbh, $broken);
            $this->fail('A section listed twice should have failed.');
        } catch (PDOException) {
            $this->assertSame(
                ['1-200'],
                $dbh->query('SELECT section_number FROM code_sections')->fetchAll(PDO::FETCH_COLUMN)
            );
        } finally {
            $dbh->exec('DELETE FROM code_structure');
            $dbh->exec('DELETE FROM code_sections');
            $dbh->exec('DELETE FROM code_references');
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
        // these tables yet.
        if ($dbh->query("SHOW TABLES LIKE 'code_sections'")->fetchColumn() === false) {
            $this->markTestSkipped('The test database has no code_sections table');
        }

        return $dbh;
    }

    /** What CodeStructure::read() returns for one section in chapter 2.1 of title 1. */
    private function code(string $section, string $catchLine): array
    {
        return [
            'structure' => [
                '1/2.1' => ['token' => '1/2.1', 'parent_token' => '1', 'label' => 'chapter', 'identifier' => '2.1',
                    'name' => 'Rules', 'depth' => 2, 'order_by' => 1],
                '1' => ['token' => '1', 'parent_token' => null, 'label' => 'title', 'identifier' => '1',
                    'name' => 'General Provisions', 'depth' => 1, 'order_by' => 1],
            ],
            'sections' => [['section_number' => $section, 'catch_line' => $catchLine, 'structure_token' => '1/2.1',
                'title_token' => '1', 'chapter_token' => '1/2.1']],
            'references' => [[$section, '1-201']],
        ];
    }

    /** One unit of a section's ancestry, as vacode.org gives it. */
    private function unit(int $id, ?int $parent, string $label, string $identifier, string $name, int $order,
        string $token): array
    {
        return [
            'id' => $id, 'parent_id' => $parent, 'label' => $label, 'identifier' => $identifier, 'name' => $name,
            'depth' => substr_count($token, '/') + 1, 'order_by' => $order,
            'permalink' => ['token' => $token, 'url' => '/' . $token . '/'],
        ];
    }

    /** One file of the download. */
    private function law(string $section, string $catchLine, array $ancestry, array $cites = []): array
    {
        return [
            'section_number' => $section,
            'catch_line'     => $catchLine,
            'ancestry'       => $ancestry,
            'refers_to'      => array_map(static fn(string $s): array => ['section_number' => $s], $cites),
        ];
    }

    /** @param array<string, array|string> $files */
    private function zip(array $files): void
    {
        $this->zip = tempnam(sys_get_temp_dir(), 'code-json-test-');
        $zip = new ZipArchive();
        $zip->open($this->zip, ZipArchive::OVERWRITE);
        foreach ($files as $name => $contents) {
            $zip->addFromString($name, is_array($contents) ? json_encode($contents) : $contents);
        }
        $zip->close();
    }
}
