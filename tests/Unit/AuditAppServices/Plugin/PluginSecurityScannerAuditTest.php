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
        $require = $scanner->scanSource("<?php\nrequire_once __DIR__ . '/helper.php';\n", 'plugin.php');

        self::assertContains(PluginSecurityScanner::CAPABILITY_CODE_EXECUTION, $include['detected_capabilities']);
        self::assertContains(PluginSecurityScanner::CAPABILITY_FILESYSTEM_READ, $include['detected_capabilities']);
        self::assertContains(PluginSecurityScanner::CAPABILITY_CODE_EXECUTION, $require['detected_capabilities']);
    }
}
