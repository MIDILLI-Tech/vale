<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use ValeApp\App\Commands\ExportCommand;
use ValeApp\Application\Maintenance\ExportImportService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

#[CoversNothing]
final class ExportCommandAuditTest extends TestCase
{
    private string $outputPath;

    protected function setUp(): void
    {
        $this->outputPath = sys_get_temp_dir() . '/vl_export_audit_' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->outputPath);
        @unlink(str_replace('.json', '.zip', $this->outputPath));
    }

    public function testInvalidUtf8DoesNotProduceAnEmptySuccessfulExport(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE ' . VL_DB_PREFIX . 'settings (id INTEGER PRIMARY KEY, `key` TEXT, value TEXT)');
        $db->insert(VL_DB_PREFIX . 'settings', ['id' => 1, 'key' => 'broken', 'value' => "\xB1\x31"]);

        $service = new ExportImportService($db, $this->createStub(SettingsRepositoryInterface::class));
        $tester  = new CommandTester(new ExportCommand($service));
        $exit    = $tester->execute(['--type' => ['site_settings'], '--output' => $this->outputPath]);

        self::assertSame(1, $exit);
        self::assertFileDoesNotExist($this->outputPath);
        self::assertStringContainsString('Failed to encode export data as JSON', $tester->getDisplay());
    }
}
