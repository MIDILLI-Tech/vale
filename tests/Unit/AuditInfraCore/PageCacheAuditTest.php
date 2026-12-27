<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Cache\PageCache;

final class PageCacheAuditTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/vl_pc_audit_' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->cacheDir);
    }

    public function testMalformedUrlIsNotCachedInsteadOfThrowing(): void
    {
        $cache = new PageCache($this->cacheDir, 60, ['/admin*']);

        self::assertNull($cache->get('http:///', 'guest'));
        self::assertFalse($cache->put('http:///', '<html>bad</html>', 'guest'));
    }
}
