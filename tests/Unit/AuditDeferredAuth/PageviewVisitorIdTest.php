<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredAuth;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\SimpleCache\CacheInterface;
use ReflectionMethod;
use ValeApp\App\Middleware\PageviewMiddleware;
use ValeApp\Domain\Analytics\Repository\PageviewRepositoryInterface;
use ValeApp\Infrastructure\Analytics\GeoIpResolver;
use ValeApp\Infrastructure\Analytics\UserAgentParser;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\IpAnonymizer;

final class PageviewVisitorIdTest extends TestCase
{
    public function testRemovePrivacyModeUsesStableSessionBasedVisitorId(): void
    {
        $middleware = $this->middleware();

        $first  = $this->visitorId($middleware, '203.0.113.10', ['vl_session' => 'session-one']);
        $second = $this->visitorId($middleware, '198.51.100.20', ['vl_session' => 'session-one']);
        $other  = $this->visitorId($middleware, '203.0.113.10', ['vl_session' => 'session-two']);

        self::assertSame($first, $second, 'Same visitor session must produce the same visitor id even when the IP changes.');
        self::assertNotSame($first, $other, 'A different session must produce a different visitor id.');
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $first);
    }

    public function testRemovePrivacyModeWithoutCookieIsStableForSameClient(): void
    {
        $middleware = $this->middleware();

        $first  = $this->visitorId($middleware, '203.0.113.10', []);
        $second = $this->visitorId($middleware, '203.0.113.10', []);

        self::assertSame($first, $second, 'A cookieless visitor must not get a random id on every request.');
    }

    private function middleware(): PageviewMiddleware
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'ip_privacy_mode' ? 'remove' : $default,
        );

        return new PageviewMiddleware(
            $this->createStub(PageviewRepositoryInterface::class),
            $settings,
            new GeoIpResolver(''),
            new UserAgentParser(),
            new IpAnonymizer(),
            $this->createStub(Connection::class),
            $this->createStub(CacheInterface::class),
        );
    }

    /** @param array<string, string> $cookies */
    private function visitorId(PageviewMiddleware $middleware, string $ip, array $cookies): string
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getServerParams')->willReturn([
            'REMOTE_ADDR'     => $ip,
            'HTTP_USER_AGENT' => 'AuditBrowser/1.0',
        ]);
        $request->method('getCookieParams')->willReturn($cookies);
        $request->method('getHeaderLine')->willReturn('');

        /** @var string $id */
        $id = (new ReflectionMethod($middleware, 'buildVisitorId'))->invoke($middleware, $request);

        return $id;
    }
}
