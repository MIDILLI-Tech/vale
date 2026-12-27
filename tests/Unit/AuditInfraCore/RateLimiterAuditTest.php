<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Security\RateLimiter;

final class RateLimiterAuditTest extends TestCase
{
    private string $storagePath;

    protected function setUp(): void
    {
        $this->storagePath = sys_get_temp_dir() . '/vl_rl_audit_' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storagePath);
    }

    public function testEquivalentIpv6AddressesShareTheSameCounter(): void
    {
        $limiter = new RateLimiter($this->storagePath);

        self::assertTrue($limiter->attempt('login', '2001:db8::1', 2, 60));
        self::assertTrue($limiter->attempt('login', '2001:db8::1', 2, 60));
        self::assertFalse($limiter->attempt('login', '2001:0db8:0:0:0:0:0:1', 2, 60));
        self::assertFalse($limiter->attempt('login', '2001:DB8::1', 2, 60));
    }
}
