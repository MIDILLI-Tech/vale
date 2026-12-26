<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\App\Controllers\Front;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\AuthController;
use ValeApp\Application\Auth\LoginUseCase;
use ValeApp\Application\Auth\LogoutUseCase;
use ValeApp\Application\Auth\RegisterUseCase;
use ValeApp\Application\Auth\TwoFactorService;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Roles\Repository\RoleRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Repository\WebhookRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\RateLimiter;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class AuthControllerSsoTest extends TestCase
{
    private function createLoginUseCase(): LoginUseCase
    {
        return new LoginUseCase(
            $this->createStub(UserRepositoryInterface::class),
            new PasswordHasher(PASSWORD_BCRYPT, 4),
            $this->createStub(SessionManager::class),
            $this->createStub(RoleRepositoryInterface::class),
            new RateLimiter(sys_get_temp_dir() . '/vl_sso_test_' . uniqid()),
            $this->createStub(DbalSettingsRepository::class)
        );
    }

    private function createRegisterUseCase(): RegisterUseCase
    {
        return new RegisterUseCase(
            $this->createStub(UserRepositoryInterface::class),
            $this->createStub(SubscriberRepositoryInterface::class),
            new PasswordHasher(PASSWORD_BCRYPT, 4),
            $this->createStub(EventDispatcherInterface::class),
        );
    }

    private function createLogoutUseCase(): LogoutUseCase
    {
        return new LogoutUseCase(
            $this->createStub(SessionManager::class)
        );
    }

    private function createTwoFactorService(): TwoFactorService
    {
        return new TwoFactorService();
    }

    private function createMailService(): MailService
    {
        return new MailService(
            $this->createStub(MailInterface::class),
            $this->createStub(Twig::class),
            $this->createStub(DbalSettingsRepository::class),
            $this->createStub(Translator::class),
            $this->createStub(ThemeManager::class)
        );
    }

    private function createWebhookService(): OutboundWebhookService
    {
        return new OutboundWebhookService(
            $this->createStub(WebhookRepositoryInterface::class)
        );
    }

    private function createSsoController(
        SessionManager $session,
        DbalSettingsRepository $settings,
        UserRepositoryInterface $users,
        array $oauthUserInfo,
    ): AuthController {
        $twig             = $this->createStub(Twig::class);
        $loginUseCase     = $this->createLoginUseCase();
        $logoutUseCase    = $this->createLogoutUseCase();
        $registerUseCase  = $this->createRegisterUseCase();
        $twoFactorService = $this->createTwoFactorService();
        $mail             = $this->createMailService();
        $roleRepo         = $this->createStub(RoleRepositoryInterface::class);
        $events           = $this->createStub(EventDispatcherInterface::class);
        $webhookService   = $this->createWebhookService();

        return new class (
            $twig,
            $loginUseCase,
            $logoutUseCase,
            $registerUseCase,
            $twoFactorService,
            $session,
            $mail,
            $users,
            $settings,
            $roleRepo,
            $events,
            $webhookService,
            $oauthUserInfo
        ) extends AuthController {
            private array $oauthUserInfo;

            public function __construct(
                Twig $twig,
                LoginUseCase $loginUseCase,
                LogoutUseCase $logoutUseCase,
                RegisterUseCase $registerUseCase,
                TwoFactorService $twoFactorService,
                SessionManager $session,
                MailService $mail,
                UserRepositoryInterface $users,
                DbalSettingsRepository $settings,
                RoleRepositoryInterface $roleRepo,
                EventDispatcherInterface $events,
                OutboundWebhookService $webhookService,
                array $oauthUserInfo,
            ) {
                parent::__construct($twig, $loginUseCase, $logoutUseCase, $registerUseCase, $twoFactorService, $session, $mail, $users, $settings, $roleRepo, $events, $webhookService);
                $this->oauthUserInfo = $oauthUserInfo;
            }

            protected function exchangeCodeForToken(string $provider, string $tokenUrl, string $clientId, string $clientSecret, string $code, string $callbackUrl): ?array
            {
                return ['access_token' => 'dummy_token'];
            }

            protected function fetchOAuthUserInfo(string $provider, string $userUrl, string $accessToken): ?array
            {
                return $this->oauthUserInfo;
            }
        };
    }

    public function testBlocksNewUserWhenGlobalRegistrationDisabled(): void
    {
        $session = $this->createMock(SessionManager::class);
        $session->method('get')->willReturnCallback(function (string $key, mixed $default = null) {
            return match ($key) {
                'sso_is_register' => false,
                'sso_state'       => 'test_state',
                default           => $default,
            };
        });

        $session->expects($this->once())
            ->method('flash')
            ->with('error', 'Registration is currently closed to new members.');

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(function (string $key, ?string $default = '') {
            return match ($key) {
                'registration_enabled'     => '0',
                'sso_google_client_id'     => 'client_id',
                'sso_google_client_secret' => 'client_secret',
                default                    => $default,
            };
        });

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findBySsoProvider')->willReturn(null);
        $users->method('findByEmail')->willReturn(null);

        $controller = $this->createSsoController($session, $settings, $users, [
            'sub'            => 'google_123',
            'email'          => 'newuser@example.com',
            'name'           => 'New User',
            'email_verified' => true,
        ]);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/callback/google')
            ->withQueryParams(['state' => 'test_state', 'code' => 'valid_code']);

        $result = $controller->ssoCallback($request, new Response(), ['provider' => 'google']);

        $this->assertSame(302, $result->getStatusCode());
        $this->assertStringContainsString('/login', $result->getHeaderLine('Location'));
    }

    public function testRedirectsNewUserToRegisterWhenSsoRegistrationDisabledButGlobalEnabled(): void
    {
        $session = $this->createMock(SessionManager::class);
        $session->method('get')->willReturnCallback(function (string $key, mixed $default = null) {
            return match ($key) {
                'sso_is_register' => false,
                'sso_state'       => 'test_state',
                default           => $default,
            };
        });

        $session->expects($this->once())
            ->method('flash')
            ->with('info', 'No account found with this SSO. You can register with your email and link your SSO account later.');

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(function (string $key, ?string $default = '') {
            return match ($key) {
                'registration_enabled'     => '1',
                'sso_registration_enabled' => '0',
                'sso_google_client_id'     => 'client_id',
                'sso_google_client_secret' => 'client_secret',
                default                    => $default,
            };
        });

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findBySsoProvider')->willReturn(null);
        $users->method('findByEmail')->willReturn(null);

        $controller = $this->createSsoController($session, $settings, $users, [
            'sub'            => 'google_123',
            'email'          => 'newuser@example.com',
            'name'           => 'New User',
            'email_verified' => true,
        ]);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/callback/google')
            ->withQueryParams(['state' => 'test_state', 'code' => 'valid_code']);

        $result = $controller->ssoCallback($request, new Response(), ['provider' => 'google']);

        $this->assertSame(302, $result->getStatusCode());
        $this->assertStringContainsString('/register', $result->getHeaderLine('Location'));
    }

    public function testAllowsExistingUserWhenSsoRegistrationDisabled(): void
    {
        $existingUser = new User(new Email('existing@example.com'), 'password_hash', 'Existing User');
        $existingUser->setId(10);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(function (string $key, mixed $default = null) {
            return match ($key) {
                'sso_is_register' => false,
                'sso_state'       => 'test_state',
                default           => $default,
            };
        });

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(function (string $key, ?string $default = '') {
            return match ($key) {
                'registration_enabled'     => '1',
                'sso_registration_enabled' => '0',
                'sso_google_client_id'     => 'client_id',
                'sso_google_client_secret' => 'client_secret',
                default                    => $default,
            };
        });

        $roleRepo = $this->createStub(RoleRepositoryInterface::class);
        $roleRepo->method('findPermissionSlugsForUser')->willReturn([]);

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findBySsoProvider')->willReturn($existingUser);

        $twig             = $this->createStub(Twig::class);
        $loginUseCase     = $this->createLoginUseCase();
        $logoutUseCase    = $this->createLogoutUseCase();
        $registerUseCase  = $this->createRegisterUseCase();
        $twoFactorService = $this->createTwoFactorService();
        $mail             = $this->createMailService();
        $events           = $this->createStub(EventDispatcherInterface::class);
        $webhookService   = $this->createWebhookService();

        $controller = new class (
            $twig,
            $loginUseCase,
            $logoutUseCase,
            $registerUseCase,
            $twoFactorService,
            $session,
            $mail,
            $users,
            $settings,
            $roleRepo,
            $events,
            $webhookService
        ) extends AuthController {
            protected function exchangeCodeForToken(string $provider, string $tokenUrl, string $clientId, string $clientSecret, string $code, string $callbackUrl): ?array
            {
                return ['access_token' => 'dummy_token'];
            }

            protected function fetchOAuthUserInfo(string $provider, string $userUrl, string $accessToken): ?array
            {
                return [
                    'sub'            => 'google_123',
                    'email'          => 'existing@example.com',
                    'name'           => 'Existing User',
                    'email_verified' => true,
                ];
            }
        };

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/callback/google')
            ->withQueryParams(['state' => 'test_state', 'code' => 'valid_code']);

        $result = $controller->ssoCallback($request, new Response(), ['provider' => 'google']);

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame('/', $result->getHeaderLine('Location'));
    }

    public function testDeactivatedUserCannotLogInThroughSso(): void
    {
        $user = $this->existingUser();
        $user->setIsActive(false);
        $state = $this->runCallback('google', $user, null);

        self::assertArrayNotHasKey('user_id', $state['session']);
        self::assertStringContainsString('/login', $state['location']);
    }

    public function testSsoStillRequiresTheSecondFactor(): void
    {
        $user = $this->existingUser();
        $user->setTwoFactorEnabled(true);
        $state = $this->runCallback('google', $user, null);

        self::assertArrayNotHasKey('user_id', $state['session']);
        self::assertSame(10, $state['session']['two_factor_user_id']);
        self::assertStringContainsString('/login/two-factor', $state['location']);
    }

    public function testMicrosoftMailNeverLinksToAnExistingAccount(): void
    {
        $user  = $this->existingUser();
        $state = $this->runCallback('microsoft', null, $user);

        self::assertArrayNotHasKey('user_id', $state['session']);
        self::assertNull($user->getSsoProviderId());
    }

    public function testLinkingDiscardsThePasswordOfAnUnconfirmedRegistration(): void
    {
        $user = $this->existingUser();
        $user->setEmailVerifiedAt(null);
        $user->setIsActive(false);
        $user->setVerificationToken('squatter');
        $state = $this->runCallback('google', null, $user);

        self::assertSame(10, $state['session']['user_id']);
        self::assertNotSame('password_hash', $user->getPassword());
        self::assertNull($user->getVerificationToken());
    }

    public function testStateIssuedForAnotherProviderIsRefused(): void
    {
        $state = $this->runCallback('google', $this->existingUser(), null, ['sso_provider' => 'github']);

        self::assertArrayNotHasKey('user_id', $state['session']);
    }

    public function testRedirectCannotLeaveTheSiteThroughControlCharacters(): void
    {
        foreach (["/\t/evil.example", '//evil.example', '/\\evil.example', 'https://evil.example'] as $target) {
            $state = $this->runCallback('google', $this->existingUser(), null, ['redirect_after_login' => $target]);
            self::assertSame('/', $state['location'], $target);
        }

        $state = $this->runCallback('google', $this->existingUser(), null, ['redirect_after_login' => '/shop?page=2']);
        self::assertSame('/shop?page=2', $state['location']);
    }

    private function existingUser(): User
    {
        $user = new User(new Email('existing@example.com'), 'password_hash', 'Existing User');
        $user->setId(10);
        $user->setEmailVerifiedAt(new \DateTimeImmutable('2026-01-01'));

        return $user;
    }

    /**
     * @param array<string, mixed> $sessionData
     * @return array{session: array<string, mixed>, location: string}
     */
    private function runCallback(string $provider, ?User $linked, ?User $sameEmail, array $sessionData = []): array
    {
        $data    = $sessionData + ['sso_state' => 'test_state', 'sso_provider' => $provider];
        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(static function (string $key, mixed $default = null) use (&$data): mixed {
            return $data[$key] ?? $default;
        });
        $session->method('has')->willReturnCallback(static function (string $key) use (&$data): bool {
            return isset($data[$key]);
        });
        $session->method('set')->willReturnCallback(static function (string $key, mixed $value) use (&$data): void {
            $data[$key] = $value;
        });
        $session->method('remove')->willReturnCallback(static function (string $key) use (&$data): void {
            unset($data[$key]);
        });

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = ''): ?string => str_contains($key, '_client_') ? 'configured' : $default,
        );

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findBySsoProvider')->willReturn($linked);
        $users->method('findByEmail')->willReturn($sameEmail);

        $controller = $this->createSsoController($session, $settings, $users, [
            'sub'            => 'provider_123',
            'id'             => 'provider_123',
            'email'          => 'existing@example.com',
            'mail'           => 'existing@example.com',
            'name'           => 'Existing User',
            'email_verified' => true,
        ]);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/callback/' . $provider)
            ->withQueryParams(['state' => 'test_state', 'code' => 'valid_code']);

        $response = $controller->ssoCallback($request, new Response(), ['provider' => $provider]);

        return ['session' => $data, 'location' => $response->getHeaderLine('Location')];
    }
}
