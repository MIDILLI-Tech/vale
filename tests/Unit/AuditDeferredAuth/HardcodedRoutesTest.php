<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredAuth;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;
use ValeApp\App\Controllers\Front\MembershipCheckoutController;
use ValeApp\App\Middleware\AuthMiddleware;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;

final class HardcodedRoutesTest extends TestCase
{
    public function testAuthMiddlewareRedirectsToConfiguredLoginPrefix(): void
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $key === 'routing_login_prefix' ? '/signin' : $default,
        );

        $session = $this->createStub(SessionManager::class);
        $session->method('has')->willReturn(false);

        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')->willReturn('/admin/posts');
        $uri->method('getQuery')->willReturn('');

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getUri')->willReturn($uri);

        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(200));

        $middleware = new AuthMiddleware($session, $settings);
        $response   = $middleware->process($request, $handler);
        $location   = $response->getHeaderLine('Location');

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/signin', $location);
        self::assertStringNotContainsString('/login', $location);
    }

    public function testMembershipMailUrlUsesConfiguredMembershipPrefix(): void
    {
        self::assertTrue(method_exists(MembershipCheckoutController::class, 'membershipUrl'));

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => match ($key) {
                'routing_membership_prefix' => '/plans',
                default                     => $default,
            },
        );

        $controller = (new \ReflectionClass(MembershipCheckoutController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(MembershipCheckoutController::class, 'settings'))->setValue($controller, $settings);

        $url = (new \ReflectionMethod(MembershipCheckoutController::class, 'membershipUrl'))->invoke($controller, 'tr');

        self::assertIsString($url);
        self::assertStringContainsString('/plans', $url);
        self::assertStringNotContainsString('/membership', $url);
    }
}
