<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RsMachine\DataChecks;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';
require_once __DIR__ . '/../../includes/class.Database.php';

class DataChecksTest extends TestCase
{
    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        try {
            $connection = new Database()->connect();
        } catch (Throwable) {
            $connection = false;
        }
        if ($connection instanceof PDO) {
            $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo = $connection;
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo instanceof PDO && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function requireDatabase(): PDO
    {
        if (!$this->pdo instanceof PDO) {
            $this->markTestSkipped('No database connection is available.');
        }
        return $this->pdo;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function checkNames(): array
    {
        $names = [];
        foreach (array_keys(DataChecks::checks()) as $name) {
            $names[$name] = [$name];
        }
        return $names;
    }

    #[DataProvider('checkNames')]
    public function testCheckIsWellFormed(string $name): void
    {
        $check = DataChecks::checks()[$name];
        $this->assertMatchesRegularExpression('/^[a-z_]+$/', $name);
        $this->assertNotSame('', trim($check['problem']));
        $this->assertContains($check['level'], [DataChecks::NOTICE, DataChecks::ALERT]);
        $this->assertStringContainsString(' AS item', $check['sql'], 'A check returns one column, item.');
    }

    /**
     * Every check's query runs against the test database's schema, and returns strings.
     */
    #[DataProvider('checkNames')]
    public function testCheckRuns(string $name): void
    {
        $pdo = $this->requireDatabase();
        $placeholders = DataChecks::placeholders($pdo, (int) SESSION_ID, new DateTimeImmutable('today'));

        $items = DataChecks::run($pdo, DataChecks::checks()[$name]['sql'], $placeholders);

        $this->assertSame(array_values(array_unique($items)), $items);
        foreach ($items as $item) {
            $this->assertIsString($item);
        }
    }

    public function testPlaceholdersListSessions(): void
    {
        $pdo = $this->requireDatabase();
        $placeholders = DataChecks::placeholders($pdo, 34, new DateTimeImmutable('today'));

        foreach (['{sessions}', '{final}', '{final_regular}'] as $placeholder) {
            $this->assertMatchesRegularExpression('/^\d+(, \d+)*$/', $placeholders[$placeholder]);
        }
        $this->assertSame('34', $placeholders['{current}']);
        // A derived table that can be joined, even when no session qualifies.
        $this->assertCount(1, $pdo->query('SELECT * FROM (' . $placeholders['{narratives_final}'] . ') f LIMIT 1')
            ->fetchAll());
    }

    public function testACheckFindsWhatItShould(): void
    {
        $pdo = $this->requireDatabase();
        $placeholders = DataChecks::placeholders($pdo, (int) SESSION_ID, new DateTimeImmutable('today'));
        $session_id = max(array_map(intval(...), explode(', ', $placeholders['{sessions}'])));
        if ($session_id === 0) {
            $this->markTestSkipped('The test database has no recent session.');
        }
        $sql = DataChecks::checks()['bill_chamber']['sql'];

        // Rolled back in tearDown(). The check runs on the same connection, so it sees the bill.
        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO bills (number, session_id, chamber, chief_patron_id, date_introduced, date_created)
            VALUES ("hb9999", :session_id, "senate", 1, CURDATE(), NOW())'
        )->execute([':session_id' => $session_id]);

        $items = DataChecks::run($pdo, $sql, $placeholders);
        $this->assertCount(1, array_filter($items, static fn(string $item) => str_ends_with($item, ' hb9999')));
    }
}
