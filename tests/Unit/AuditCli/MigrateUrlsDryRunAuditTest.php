<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use ValeApp\App\Commands\MigrateUrlsCommand;

#[CoversNothing]
final class MigrateUrlsDryRunAuditTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE ' . VL_DB_PREFIX . 'menu_items (id INTEGER PRIMARY KEY, url TEXT)');
        $this->db->insert(VL_DB_PREFIX . 'menu_items', ['id' => 1, 'url' => '/vale/already-migrated']);
        $this->db->insert(VL_DB_PREFIX . 'menu_items', ['id' => 2, 'url' => '/needs-migration']);
    }

    public function testDryRunCountsOnlyRowsThatWouldActuallyChange(): void
    {
        $tester = new CommandTester(new MigrateUrlsCommand($this->db));
        $exit   = $tester->execute(['--from' => '', '--to' => '/vale', '--dry-run' => true]);

        self::assertSame(0, $exit);
        $display = $tester->getDisplay();
        self::assertStringContainsString('1 rows would be updated', $display);
        self::assertStringNotContainsString('2 rows would be updated', $display);
    }
}
