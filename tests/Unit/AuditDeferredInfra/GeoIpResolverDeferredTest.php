<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredInfra;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Analytics\GeoIpResolver;

final class GeoIpResolverDeferredTest extends TestCase
{
    public function testDbIpDownloadMonthsDoNotSkipPreviousMonthOnThe31st(): void
    {
        $method = new \ReflectionMethod(GeoIpResolver::class, 'dbIpMonthCandidates');

        self::assertSame(
            ['2026-03', '2026-02'],
            $method->invoke(null, new \DateTimeImmutable('2026-03-31 12:00:00')),
        );
        self::assertSame(
            ['2026-01', '2025-12'],
            $method->invoke(null, new \DateTimeImmutable('2026-01-01 00:00:00')),
        );
    }

    public function testMalformedIp2LocationPointerAtEndDoesNotWarn(): void
    {
        $header = chr(1) . chr(1) . "\0\0\0"
            . pack('V', 1)   // IPv4 count
            . pack('V', 22)  // IPv4 base (1-based; rows start at byte 21)
            . pack('V', 0)   // IPv6 count
            . pack('V', 0);  // IPv6 base

        $bin = str_pad(
            $header . pack('V', ip2long('1.2.3.4')) . pack('V', 64),
            64,
            "\0",
        );

        $resolver = new GeoIpResolver();
        $resolver->configure(GeoIpResolver::MODE_IP2LOCATION_COUNTRY);
        $method = new \ReflectionMethod(GeoIpResolver::class, 'ip2LocationLookup');

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });

        try {
            $result = $method->invoke($resolver, $bin, '1.2.3.4');
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertNull($result);
    }
}
