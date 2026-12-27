<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use ValeApp\App\Commands\PluginDisableCommand;
use ValeApp\Application\Plugin\PluginManager;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Infrastructure\Cache\PageCache;

#[CoversNothing]
final class PluginDisableDryRunAuditTest extends TestCase
{
    public function testDryRunDoesNotFlushPageCache(): void
    {
        $cacheDir = sys_get_temp_dir() . '/vl_plugin_dryrun_' . bin2hex(random_bytes(6));
        mkdir($cacheDir, 0775, true);
        $pluginsDir = sys_get_temp_dir() . '/vl_plugin_dryrun_plugins_' . bin2hex(random_bytes(6));
        mkdir($pluginsDir, 0775, true);

        try {
            $cache = new PageCache($cacheDir);
            $cache->put('/cached-page', '<html>cached</html>');
            self::assertCount(1, glob($cacheDir . '/*.html') ?: []);

            $settings = $this->createStub(SettingsRepositoryInterface::class);
            $settings->method('get')->willReturnCallback(
                static fn (string $key, mixed $default = null): mixed => $key === PluginManager::SETTINGS_KEY
                    ? json_encode(['demo'])
                    : $default,
            );
            $manager = new PluginManager($settings, $pluginsDir, '0.0.0');

            $tester = new CommandTester(new PluginDisableCommand($manager, $cache));
            $exit   = $tester->execute(['slug' => 'demo', '--dry-run' => true]);

            self::assertSame(0, $exit);
            self::assertCount(1, glob($cacheDir . '/*.html') ?: [], 'dry-run must not delete cached pages');
        } finally {
            foreach (glob($cacheDir . '/*.html') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($cacheDir);
            @rmdir($pluginsDir);
        }
    }
}
