<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Update;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Update\MaintenanceMode;
use ValeApp\Application\Update\UpdateService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

final class UpdateMaintenanceMessageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/vl_update_maint_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/database/migrations', 0777, true);
        mkdir($this->root . '/storage', 0777, true);
        file_put_contents($this->root . '/database/migrations/.gitkeep', '');
        file_put_contents($this->root . '/phinx.php', <<<'PHP'
<?php

return [
    'paths' => [
        'migrations' => '%%PHINX_CONFIG_DIR%%/database/migrations',
    ],
    'environments' => [
        'default_migration_table' => 'vl_migrations',
        'default_environment'     => 'default',
        'default'                 => [
            'adapter' => 'sqlite',
            'name'    => __DIR__ . '/storage/test.sqlite',
            'suffix'  => '',
        ],
    ],
    'version_order' => 'creation',
];
PHP);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testApplyMaintenanceMessageUsesConfiguredSiteName(): void
    {
        $zipPath = $this->root . '/release.zip';
        $zip     = new \ZipArchive();
        self::assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('version.php', "<?php return '1.2.3';");
        $zip->close();

        $captured = null;
        $root     = $this->root;

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'site_name' ? 'Acme Shop' : $default,
        );
        $settings->method('set')->willReturnCallback(
            static function (string $key, mixed $value = null) use (&$captured, $root): void {
                $flag = $root . '/storage/framework/maintenance.php';
                if ($key === 'update_available_version' && file_exists($flag)) {
                    $captured = include $flag;
                }
            },
        );

        $service = new UpdateService(
            settings: $settings,
            rootDir: $this->root,
            manifestUrl: '',
            maintenanceMode: new MaintenanceMode($this->root),
        );

        $service->apply($zipPath, ['version' => '1.2.3']);

        self::assertIsArray($captured);
        self::assertSame('updating', $captured['reason'] ?? null);
        self::assertSame('Acme Shop is being updated. Please check back in a moment.', $captured['message'] ?? null);
        self::assertFileDoesNotExist($this->root . '/storage/framework/maintenance.php');
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }
}
