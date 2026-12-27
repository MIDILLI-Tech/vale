<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditContentMedia;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Content\RedirectService;
use ValeApp\Infrastructure\Media\AvatarStorage;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Theme\ThemeManager;

final class ThemeRedirectAuditTest extends TestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/vl_audit_theme_' . bin2hex(random_bytes(6));
        mkdir($this->baseDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->baseDir);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function testThemeManagerRejectsParentThemePathTraversal(): void
    {
        $themes = $this->baseDir . '/themes';
        mkdir($themes . '/child/templates', 0o777, true);
        mkdir($this->baseDir . '/outside/templates', 0o777, true);
        file_put_contents($themes . '/child/theme.json', json_encode(['parent' => '../outside']));

        $manager = new ThemeManager($themes, 'child');
        $paths   = $manager->buildTemplatePaths($this->baseDir . '/resources/views');

        foreach ($paths as $path) {
            self::assertStringNotContainsString('/../', $path);
            self::assertStringNotContainsString($this->baseDir . '/outside', $path);
        }
    }

    public function testThemeManagerRejectsSlugPathTraversalInThemeJsonLookups(): void
    {
        $themes = $this->baseDir . '/themes';
        mkdir($themes . '/real', 0o777, true);
        file_put_contents($themes . '/real/theme.json', json_encode([
            'color_variables' => ['--custom' => ['label' => 'Custom', 'default' => '#123456']],
            'tables'          => ['border' => '#abcdef', 'header_background' => '#654321'],
        ]));

        $manager = new ThemeManager($themes, 'real');

        $schema  = $manager->getColorVariablesSchema('../themes/real');
        $palette = $manager->getTablePalette('../themes/real');

        self::assertArrayNotHasKey('--custom', $schema);
        self::assertNotSame('#abcdef', $palette['border']);
    }

    public function testAutomaticRedirectDoesNotDeleteManualAliasAtItsOldPath(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE vl_redirects (old_path TEXT, new_path TEXT, is_prefix INTEGER, is_manual INTEGER, created_at TEXT)'
        );

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturn('1');

        $service = new RedirectService($connection, $settings);

        // Editor alias: /b -> /a
        $service->recordRedirect('/b', '/a', false, true);
        // Later automatic slug change: /a -> /b
        $service->recordRedirect('/a', '/b', false, false);

        self::assertSame(['/b'], $service->findManualAliases('/a'));
    }

    public function testAvatarStorageVersionRejectsPathTraversal(): void
    {
        $uploads = $this->baseDir . '/uploads';
        mkdir($uploads . '/avatars', 0o777, true);
        file_put_contents($this->baseDir . '/secret.txt', 'secret');

        $storage = new AvatarStorage($uploads);

        self::assertNull($storage->version('../secret.txt'));
        // The versioned URL must not leak the mtime of a file outside uploads.
        $url = $storage->versionedUrl('../secret.txt');
        self::assertTrue($url === null || !str_contains($url, '?v='));
    }
}
