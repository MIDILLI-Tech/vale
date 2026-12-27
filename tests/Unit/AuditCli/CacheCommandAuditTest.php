<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use ValeApp\App\Commands\CacheClearCommand;
use ValeApp\App\Commands\CacheWarmCommand;

#[CoversNothing]
final class CacheCommandAuditTest extends TestCase
{
    public function testClearRejectsUnknownCacheTypeInsteadOfClearingEverything(): void
    {
        $tester = new CommandTester(new CacheClearCommand());
        $exit   = $tester->execute(['type' => 'contianer', '--dry-run' => true]);

        self::assertSame(2, $exit);
        self::assertStringNotContainsString('would clear', $tester->getDisplay());
    }

    public function testContainerWarmCompilesTheClassNameProductionBootstrapLoads(): void
    {
        $compileDir = base_path('storage/cache/container');
        if (!is_dir($compileDir)) {
            mkdir($compileDir, 0775, true);
        }
        $definitions = base_path('config/services.php');
        $className   = 'CompiledContainer' . substr((string) md5_file($definitions), 0, 16);
        $expected    = $compileDir . '/' . $className . '.php';

        @unlink($expected);
        clearstatcache(true);
        self::assertFileDoesNotExist($expected);

        $tester = new CommandTester(new CacheWarmCommand());
        $exit   = $tester->execute(['type' => 'container']);

        clearstatcache(true);
        self::assertSame(0, $exit);
        self::assertFileExists($expected, 'cache:warm must compile ' . $className);
    }
}
