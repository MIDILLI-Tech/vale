<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Cache\FileCache;

final class FileCacheAuditTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/vl_fc_audit_' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->cacheDir);
    }

    public function testZeroTtlDoesNotStoreTheItem(): void
    {
        $cache = new FileCache($this->cacheDir);

        self::assertTrue($cache->set('zero', 'value', 0));
        self::assertSame('missing', $cache->get('zero', 'missing'));
        self::assertFalse($cache->has('zero'));
    }

    public function testNegativeTtlDeletesAnExistingItem(): void
    {
        $cache = new FileCache($this->cacheDir);
        $cache->set('key', 'old', 60);

        self::assertTrue($cache->set('key', 'new', -5));
        self::assertSame('missing', $cache->get('key', 'missing'));
        self::assertFalse($cache->has('key'));
    }

    public function testZeroSecondDateIntervalTtlDoesNotStoreTheItem(): void
    {
        $cache = new FileCache($this->cacheDir);

        $cache->set('interval', 'value', new \DateInterval('PT0S'));

        self::assertSame('missing', $cache->get('interval', 'missing'));
    }

    public function testSetMultipleAcceptsNumericStringKeys(): void
    {
        $cache = new FileCache($this->cacheDir);

        self::assertTrue($cache->setMultiple(['123' => 'one', 456 => 'two']));
        self::assertSame('one', $cache->get('123'));
        self::assertSame('two', $cache->get('456'));
    }
}
