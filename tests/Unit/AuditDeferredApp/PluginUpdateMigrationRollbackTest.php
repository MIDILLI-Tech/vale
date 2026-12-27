<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredApp;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Plugin\PluginManager;
use ValeApp\Application\Plugin\PluginMigrator;
use ValeApp\Application\Plugin\PluginUpdateService;
use ValeApp\Infrastructure\Http\SafeRemoteFetcher;
use ValeApp\Tests\Unit\Application\Plugin\InMemorySettingsRepository;

final class PluginUpdateMigrationRollbackTest extends TestCase
{
    private string $root;
    private string $pluginsDir;
    private string $workDir;
    private string $backupDir;
    private InMemorySettingsRepository $settings;
    private PluginManager $manager;
    private PluginMigrator $migrator;
    private Connection $db;

    private const FEED_URL     = 'https://1.1.1.1/demo/updates.json';
    private const DOWNLOAD_URL = 'https://1.1.1.1/demo/demo.zip';

    protected function setUp(): void
    {
        $this->root       = sys_get_temp_dir() . '/vl-plugin-deferred-' . bin2hex(random_bytes(4));
        $this->pluginsDir = $this->root . '/plugins';
        $this->workDir    = $this->root . '/work';
        $this->backupDir  = $this->root . '/backups';

        mkdir($this->pluginsDir, 0777, true);
        mkdir($this->workDir, 0777, true);
        mkdir($this->backupDir, 0777, true);

        $this->settings = new InMemorySettingsRepository();
        $this->manager  = new PluginManager($this->settings, $this->pluginsDir, '0.77.3');
        $this->db       = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->migrator = new PluginMigrator($this->manager, $this->db, $this->settings);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testFailedMigrationRollsBackMigrationsAppliedDuringTheUpdate(): void
    {
        $this->writePlugin('demo', '1.0.0');
        $this->manager->enable('demo');

        $zip = $this->buildPackage('1.1.0', [
            '20260101000000_create_audit_table.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                return [
                    'up' => static function (\Doctrine\DBAL\Connection $db): void {
                        $db->executeStatement('CREATE TABLE plugin_update_partial (id INTEGER PRIMARY KEY)');
                    },
                    'down' => static function (\Doctrine\DBAL\Connection $db): void {
                        $db->executeStatement('DROP TABLE IF EXISTS plugin_update_partial');
                    },
                ];
                PHP,
            '20260102000000_failing_migration.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                return static function (\Doctrine\DBAL\Connection $db): void {
                    throw new \RuntimeException('migration boom');
                };
                PHP,
        ]);

        $service = $this->service([
            self::FEED_URL     => $this->jsonFeed('1.1.0', $zip),
            self::DOWNLOAD_URL => $zip,
        ]);

        try {
            $service->update('demo');
            self::fail('A failed migration must abort the update.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('migration boom', $e->getMessage());
        }

        self::assertStringContainsString(
            "'version' => '1.0.0'",
            (string) file_get_contents($this->pluginsDir . '/demo/plugin.php'),
            'The old plugin files must be restored.',
        );
        self::assertFalse(
            $this->db->createSchemaManager()->tablesExist(['plugin_update_partial']),
            'A migration applied by the failed update must be rolled back.',
        );
        self::assertSame([], $this->migrator->applied('demo'));
    }

    private function service(array $responses): PluginUpdateService
    {
        $fetcher = new SafeRemoteFetcher(static function (string $url) use ($responses): array {
            $body = $responses[$url] ?? null;
            if ($body === null) {
                return ['status' => 404, 'location' => null, 'headers' => [], 'stream' => null];
            }
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $body);
            rewind($stream);

            return ['status' => 200, 'location' => null, 'headers' => [], 'stream' => $stream];
        });

        return new PluginUpdateService(
            $this->manager,
            $this->migrator,
            $this->settings,
            $fetcher,
            $this->workDir,
            $this->backupDir,
        );
    }

    private function jsonFeed(string $version, string $zip): string
    {
        return (string) json_encode([
            'version'      => $version,
            'download_url' => self::DOWNLOAD_URL,
            'sha256'       => hash('sha256', $zip),
            'changelog'    => ['Updated the demo plugin'],
        ], JSON_THROW_ON_ERROR);
    }

    private function writePlugin(string $slug, string $version): void
    {
        $dir = $this->pluginsDir . '/' . $slug;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/plugin.php', $this->manifest($version));
    }

    private function buildPackage(string $version, array $migrations): string
    {
        $source = $this->root . '/package-' . bin2hex(random_bytes(4));
        mkdir($source . '/demo', 0777, true);
        file_put_contents($source . '/demo/plugin.php', $this->manifest($version));

        foreach ($migrations as $file => $contents) {
            if (!is_dir($source . '/demo/migrations')) {
                mkdir($source . '/demo/migrations', 0777, true);
            }
            file_put_contents($source . '/demo/migrations/' . $file, $contents);
        }

        $zipPath = $this->root . '/demo-' . $version . '.zip';
        $zip     = new \ZipArchive();
        self::assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source . '/demo', \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($source . '/demo') + 1));
            $zip->addFile($file->getPathname(), 'demo/' . $relative);
        }
        $zip->close();

        return (string) file_get_contents($zipPath);
    }

    private function manifest(string $version): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n"
            . "    'name' => 'Demo',\n"
            . "    'version' => " . var_export($version, true) . ",\n"
            . "    'updates' => " . var_export(self::FEED_URL, true) . ",\n"
            . "    'register' => static function (): void {},\n"
            . "];\n";
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
