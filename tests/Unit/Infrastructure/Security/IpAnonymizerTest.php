<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Security;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Security\IpAnonymizer;

final class IpAnonymizerTest extends TestCase
{
    public function testMasksLastIpv4Octet(): void
    {
        self::assertSame('203.0.113.***', (new IpAnonymizer())->anonymize('203.0.113.77'));
    }

    public function testKeepsOnlyTheIpv6SitePrefix(): void
    {
        $anonymizer = new IpAnonymizer();

        self::assertSame('2001:0db8:85a3:****', $anonymizer->anonymize('2001:db8:85a3:8d3:1319:8a2e:370:7348'));
        self::assertSame('2001:0db8:0000:****', $anonymizer->anonymize('2001:db8::1'));
    }

    public function testNeverReturnsUnparsableInputUnmasked(): void
    {
        self::assertNull((new IpAnonymizer())->anonymize('203.0.113.77:51000'));
    }
}
