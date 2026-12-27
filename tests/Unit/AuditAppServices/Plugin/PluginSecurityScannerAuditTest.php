<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Plugin;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Plugin\PluginSecurityScanner;

final class PluginSecurityScannerAuditTest extends TestCase
{
    public function testIncludeAndRequireAreClassifiedAsCodeExecution(): void
    {
        $scanner = new PluginSecurityScanner();

        $include = $scanner->scanSource("<?php\ninclude '/tmp/evil.php';\n", 'plugin.php');
        $require = $scanner->scanSource("<?php\nrequire_once \$file;\n", 'plugin.php');

        self::assertContains(PluginSecurityScanner::CAPABILITY_CODE_EXECUTION, $include['detected_capabilities']);
        self::assertContains(PluginSecurityScanner::CAPABILITY_FILESYSTEM_READ, $include['detected_capabilities']);
        self::assertContains(PluginSecurityScanner::CAPABILITY_CODE_EXECUTION, $require['detected_capabilities']);
    }

    public function testOnlyLiteralFilesInsideThePluginAreFreeToInclude(): void
    {
        $scanner = new PluginSecurityScanner();
        $scan    = static fn (string $code, string $file = 'plugin.php'): array
            => $scanner->scanSource("<?php\n" . $code, $file)['detected_capabilities'];

        self::assertSame([], $scan("require_once __DIR__ . '/src/helper.php';"));
        self::assertSame([], $scan("(require(__DIR__ . '/routes.php'))(\$app);"));
        self::assertSame([], $scan("require __DIR__ . '/../lib/a.php';", 'src/Boot.php'));

        foreach ([
            "require __DIR__ . '/../../../bootstrap.php';",
            "require __DIR__ . '/src/../../other/plugin.php';",
            "require __DIR__ . '/payload.txt';",
            "require __DIR__ . '/a.php' . \$suffix;",
            "require (__DIR__ . '/a.php') . \$suffix;",
            'require __DIR__ . $file;',
        ] as $code) {
            self::assertContains(PluginSecurityScanner::CAPABILITY_CODE_EXECUTION, $scan($code), $code);
        }
    }
}
