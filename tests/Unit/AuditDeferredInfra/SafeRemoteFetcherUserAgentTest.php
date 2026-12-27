<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredInfra;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Http\SafeRemoteFetcher;

final class SafeRemoteFetcherUserAgentTest extends TestCase
{
    public function testUserAgentIsStrippedOfHeaderControlCharacters(): void
    {
        $method = new \ReflectionMethod(SafeRemoteFetcher::class, 'sanitizeUserAgent');

        self::assertSame(
            'Vale CMSX-Evil: 1',
            $method->invoke(null, "Vale CMS\r\nX-Evil: 1"),
        );
        self::assertSame(
            'Vale CMS',
            $method->invoke(null, "Vale\0 CMS"),
        );
        self::assertSame('Vale/1.0', $method->invoke(null, 'Vale/1.0'));
    }
}
