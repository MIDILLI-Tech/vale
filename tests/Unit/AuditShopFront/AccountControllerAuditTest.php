<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditShopFront;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\AccountController;
use ValeApp\Application\Auth\TwoFactorService;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Application\Seo\SeoState;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Cache\PageCache;
use ValeApp\Infrastructure\Media\AvatarStorage;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\RateLimiter;
use ValeApp\Infrastructure\Session\SessionManager;

final class AccountControllerAuditTest extends TestCase
{
    public function testProfileRedirectsToConfiguredLoginPrefixWhenUserIsMissing(): void
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(static function (string $key, mixed $default = null): mixed {
            return match ($key) {
                'routing_login_prefix'   => '/signin',
                'routing_account_prefix' => '/account',
                default                  => $default,
            };
        });

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findById')->willReturn(null);

        $controller = new AccountController(
            $this->createStub(Twig::class),
            $this->createStub(SessionManager::class),
            $settings,
            $users,
            new PasswordHasher(PASSWORD_BCRYPT, 4),
            $this->createStub(Connection::class),
            (new \ReflectionClass(SubscriptionService::class))->newInstanceWithoutConstructor(),
            $this->createStub(PlanRepositoryInterface::class),
            new TwoFactorService(),
            new SeoState(),
            (new \ReflectionClass(AvatarStorage::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(PageCache::class))->newInstanceWithoutConstructor(),
            new RateLimiter(sys_get_temp_dir() . '/vl_audit_rl_' . bin2hex(random_bytes(4))),
        );

        $response = $controller->profile(
            (new ServerRequestFactory())->createServerRequest('GET', '/account/profile'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/signin', $response->getHeaderLine('Location'));
        self::assertStringNotContainsString('/login', $response->getHeaderLine('Location'));
    }
}
