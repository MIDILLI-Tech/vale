<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use ValeApp\App\Commands\ImportCommand;
use ValeApp\Application\Maintenance\ExportImportService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

#[CoversNothing]
final class ImportZipAuditTest extends TestCase
{
    private string $zipPath;

    protected function setUp(): void
    {
        $this->zipPath = sys_get_temp_dir() . '/vl_import_audit_' . bin2hex(random_bytes(6)) . '.zip';
    }

    protected function tearDown(): void
    {
        @unlink($this->zipPath);
    }

    public function testZipImportSkipsMacOsResourceForkEntries(): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('__MACOSX/._site.json', 'not valid json');
        $zip->addFromString('site.json', json_encode(['version' => '1.1.0', 'site_url' => '', 'data' => []]));
        $zip->close();

        $db      = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $service = new ExportImportService($db, $this->createStub(SettingsRepositoryInterface::class));
        $tester  = new CommandTester(new ImportCommand($service));
        $exit    = $tester->execute(['--file' => $this->zipPath, '--dry-run' => true]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Import completed successfully', $tester->getDisplay());
    }
}
