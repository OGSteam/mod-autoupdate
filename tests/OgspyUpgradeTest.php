<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../core/UpdateFilesystem.php';
require_once __DIR__ . '/../core/OgspyUpgrade.php';

final class OgspyUpgradeTest extends TestCase
{
    private function database(): object
    {
        return new class {
            public array $migrations = ['old'];
            public string $version = '4.0';
            public function sql_query(string $sql): object
            {
                if (str_contains($sql, 'SELECT migration')) {
                    return (object)['rows' => array_map(static fn(string $version): array => ['migration' => $version], $this->migrations)];
                }
                if (str_contains($sql, 'SELECT value')) {
                    return (object)['rows' => [['value' => $this->version]]];
                }
                if (preg_match("/SET value = '([^']+)'/", $sql, $matches)) {
                    $this->version = $matches[1];
                }
                return (object)['rows' => []];
            }
            public function sql_fetch_assoc(object $result): array|false
            {
                return array_shift($result->rows) ?: false;
            }
            public function sql_escape_string(string $value): string
            {
                return addslashes($value);
            }
        };
    }

    public function testFailedUpgradeRollsBackNewMigrationsInReverseOrderAndRestoresVersion(): void
    {
        $db = $this->database();
        $migrationManager = new class($db) {
            public array $rolledBack = [];
            public function __construct(private object $db) {}
            public function rollbackMigration(string $version): void
            {
                $this->rolledBack[] = $version;
                $this->db->migrations = array_values(array_diff($this->db->migrations, [$version]));
            }
        };
        $upgradeManager = new class($db) {
            public function __construct(private object $db) {}
            public function checkAndUpgrade(): array
            {
                $this->db->migrations = ['old', '101', '102'];
                $this->db->version = '4.1';
                return ['status' => 'error', 'message' => 'Migration 103 failed'];
            }
        };

        try {
            autoupdateRunOgspyUpgrade($db, 'ogspy_', $migrationManager, $upgradeManager);
            self::fail('Upgrade failure was expected.');
        } catch (AutoupdateFilesystemException $exception) {
            self::assertStringContainsString('Migration 103 failed', $exception->getMessage());
        }
        self::assertSame(['102', '101'], $migrationManager->rolledBack);
        self::assertSame(['old'], $db->migrations);
        self::assertSame('4.0', $db->version);
    }

    public function testSuccessfulUpgradeKeepsNewMigration(): void
    {
        $db = $this->database();
        $migrationManager = new class {
            public function rollbackMigration(string $version): void
            {
                throw new LogicException('Rollback must not run.');
            }
        };
        $upgradeManager = new class($db) {
            public function __construct(private object $db) {}
            public function checkAndUpgrade(): array
            {
                $this->db->migrations[] = '101';
                $this->db->version = '4.1';
                return ['status' => 'success'];
            }
        };

        autoupdateRunOgspyUpgrade($db, 'ogspy_', $migrationManager, $upgradeManager);
        self::assertSame(['old', '101'], $db->migrations);
        self::assertSame('4.1', $db->version);
    }

    public function testUnsupportedSqlRollbackIsReported(): void
    {
        $db = $this->database();
        $migrationManager = new class {
            public function rollbackMigration(string $version): void
            {
                throw new RuntimeException('Rollback unsupported.');
            }
        };
        $upgradeManager = new class($db) {
            public function __construct(private object $db) {}
            public function checkAndUpgrade(): array
            {
                $this->db->migrations[] = '101';
                return ['status' => 'error', 'message' => 'Next migration failed.'];
            }
        };

        $this->expectExceptionMessage('OGSpy SQL rollback failed');
        autoupdateRunOgspyUpgrade($db, 'ogspy_', $migrationManager, $upgradeManager);
    }
}
