<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Http\SafeRemoteFetcher;

final class SafeRemoteFetcherAuditTest extends TestCase
{
    public function testFragmentOnlyRedirectKeepsTheCurrentResource(): void
    {
        $base = 'https://93.184.216.34/a/b/file.zip';

        self::assertSame(
            'https://93.184.216.34/a/b/file.zip#section',
            SafeRemoteFetcher::resolveRedirectUrl($base, '#section'),
        );
        self::assertSame(
            'https://93.184.216.34/a/b/file.zip#new',
            SafeRemoteFetcher::resolveRedirectUrl($base . '#old', '#new'),
        );
    }

    public function testRelativeRedirectNormalizesDotSegments(): void
    {
        $base = 'https://93.184.216.34/a/b/file.zip';

        self::assertSame(
            'https://93.184.216.34/a/other.zip',
            SafeRemoteFetcher::resolveRedirectUrl($base, '../other.zip'),
        );
        self::assertSame(
            'https://93.184.216.34/a/b/other.zip',
            SafeRemoteFetcher::resolveRedirectUrl($base, './other.zip'),
        );
        self::assertSame(
            'https://93.184.216.34/a/other.zip?v=2',
            SafeRemoteFetcher::resolveRedirectUrl($base, '../other.zip?v=2'),
        );
        self::assertSame(
            'https://93.184.216.34/top.zip',
            SafeRemoteFetcher::resolveRedirectUrl($base, '../../../../top.zip'),
        );
    }
}
