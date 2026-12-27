<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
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

final class AuthControllerSsoAuditTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $sessionData = [];

    /** @var list<string> */
    private array $renderedTemplates = [];

    private function stubSettings(array $map): DbalSettingsRepository
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $map) ? $map[$key] : $default,
        );
        return $settings;
    }

    private function stubTwig(): Twig
    {
        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(function ($response, string $template, array $data = []) {
            $this->renderedTemplates[] = $template;
            return $response;
        });
        return $twig;
    }

    private function stubSession(array $initial = []): SessionManager
    {
        $this->sessionData = $initial;
        $session           = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(fn (string $key, mixed $default = null): mixed => $this->sessionData[$key] ?? $default);
        $session->method('has')->willReturnCallback(fn (string $key): bool => array_key_exists($key, $this->sessionData));
        $session->method('set')->willReturnCallback(function (string $key, mixed $value): void {
            $this->sessionData[$key] = $value;
        });
        $session->method('remove')->willReturnCallback(function (string $key): void {
            unset($this->sessionData[$key]);
        });
        $session->method('flash')->willReturnCallback(function (string $key, mixed $value = null): void {
            $this->sessionData['flash_' . $key] = $value;
        });
        $session->method('destroy')->willReturnCallback(function (): void {
            $this->sessionData = [];
        });
        return $session;
    }

    private function mail(): MailService
    {
        $env = $this->createStub(\Twig\Environment::class);
        $env->method('render')->willReturn('');
        $env->method('addGlobal')->willReturn(true);
        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $default);

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(static fn (string $text): string => $text);
        $translator->method('getLocale')->willReturn('en');

        $themeManager = $this->createStub(ThemeManager::class);
        $themeManager->method('getColorVariablesSchema')->willReturn([]);
        $themeManager->method('resolveColorVariables')->willReturn([]);

        return new MailService($this->createStub(MailInterface::class), $twig, $settings, $translator, $themeManager);
    }

    private function controller(
        DbalSettingsRepository $settings,
        SessionManager $session,
        UserRepositoryInterface $users,
        ?array $oauthUserInfo = null,
    ): AuthController {
        $hasher         = new PasswordHasher(PASSWORD_BCRYPT, 4);
        $loginUseCase   = new LoginUseCase(
            $this->createStub(UserRepositoryInterface::class),
            $hasher,
            $session,
            $this->createStub(RoleRepositoryInterface::class),
            new RateLimiter(sys_get_temp_dir() . '/vl_sso_audit_' . bin2hex(random_bytes(4))),
            $settings,
        );
        $logoutUseCase   = new LogoutUseCase($session);
        $registerUseCase = new RegisterUseCase(
            $this->createStub(UserRepositoryInterface::class),
            $this->createStub(SubscriberRepositoryInterface::class),
            $hasher,
            $this->createStub(EventDispatcherInterface::class),
        );

        $base = [
            $this->stubTwig(),
            $loginUseCase,
            $logoutUseCase,
            $registerUseCase,
            new TwoFactorService(),
            $session,
            $this->mail(),
            $users,
            $settings,
            $this->createStub(RoleRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class),
            new OutboundWebhookService($this->createStub(WebhookRepositoryInterface::class)),
        ];

        if ($oauthUserInfo === null) {
            return new AuthController(...$base);
        }

        return new class ($base, $oauthUserInfo) extends AuthController {
            /**
             * @param list<mixed>          $base
             * @param array<string, mixed> $oauthUserInfo
             */
            public function __construct(array $base, private readonly array $oauthUserInfo)
            {
                parent::__construct(...$base);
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

    /** @return array<string, array{0: bool, 1: string}> */
    public static function disabledProviderFlows(): array
    {
        return [
            'registration' => [true, 'register'],
            'login'        => [false, 'login'],
        ];
    }

    #[DataProvider('disabledProviderFlows')]
    public function testSsoRedirectRejectsProviderThatIsNotEnabled(bool $register, string $query): void
    {
        $settings = $this->stubSettings([
            'registration_enabled'     => '1',
            'sso_registration_enabled' => '1',
            'sso_login_enabled'        => '1',
            'sso_reg_provider_google'  => '0',
            'sso_google_client_id'     => 'client-id',
            'sso_google_client_secret' => 'client-secret',
        ]);
        $controller = $this->controller($settings, $this->stubSession(), $this->createStub(UserRepositoryInterface::class));

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/google')
            ->withQueryParams($register ? ['register' => '1'] : []);

        $response = $controller->ssoRedirect($request, new Response(), ['provider' => 'google']);

        self::assertSame(404, $response->getStatusCode(), $query);
        self::assertSame('errors/feature-disabled.twig', $this->renderedTemplates[0] ?? null);
    }

    public function testSsoRedirectRejectsRegistrationWhenGlobalRegistrationIsDisabled(): void
    {
        $settings = $this->stubSettings([
            'registration_enabled'     => '0',
            'sso_registration_enabled' => '1',
            'sso_reg_provider_google'  => '1',
            'sso_google_client_id'     => 'client-id',
            'sso_google_client_secret' => 'client-secret',
        ]);
        $controller = $this->controller($settings, $this->stubSession(), $this->createStub(UserRepositoryInterface::class));

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/google')
            ->withQueryParams(['register' => '1']);

        $response = $controller->ssoRedirect($request, new Response(), ['provider' => 'google']);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('errors/feature-disabled.twig', $this->renderedTemplates[0] ?? null);
    }

    public function testSsoCallbackRefusesToCreateAccountForDisabledProvider(): void
    {
        $settings = $this->stubSettings([
            'registration_enabled'     => '1',
            'sso_registration_enabled' => '1',
            'sso_reg_provider_google'  => '0',
            'sso_google_client_id'     => 'client-id',
            'sso_google_client_secret' => 'client-secret',
        ]);

        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('findBySsoProvider')->willReturn(null);
        $users->method('findByEmail')->willReturn(null);
        $users->expects(self::never())->method('save');

        $session    = $this->stubSession(['sso_state' => 'test_state', 'sso_provider' => 'google', 'sso_is_register' => true]);
        $controller = $this->controller($settings, $session, $users, [
            'sub'            => 'google_123',
            'email'          => 'new@example.com',
            'name'           => 'New User',
            'email_verified' => true,
        ]);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/callback/google')
            ->withQueryParams(['state' => 'test_state', 'code' => 'valid_code']);

        $response = $controller->ssoCallback($request, new Response(), ['provider' => 'google']);

        self::assertSame(302, $response->getStatusCode());
        self::assertStringEndsWith('/login', $response->getHeaderLine('Location'));
        self::assertSame('SSO registration is disabled for this provider.', $this->sessionData['flash_error'] ?? null);
    }

    public function testSsoLoginSetsForcedTwoFactorPendingFlag(): void
    {
        $user  = $this->existingUser();
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findBySsoProvider')->willReturn($user);

        $settings = $this->stubSettings([
            'two_factor_forced_global' => '1',
            'sso_google_client_id'     => 'client-id',
            'sso_google_client_secret' => 'client-secret',
        ]);
        $session    = $this->stubSession(['sso_state' => 'test_state', 'sso_provider' => 'google']);
        $controller = $this->controller($settings, $session, $users, [
            'sub'            => 'google_123',
            'email'          => 'existing@example.com',
            'name'           => 'Existing User',
            'email_verified' => true,
        ]);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/callback/google')
            ->withQueryParams(['state' => 'test_state', 'code' => 'valid_code']);

        $response = $controller->ssoCallback($request, new Response(), ['provider' => 'google']);

        self::assertSame(302, $response->getStatusCode());
        self::assertTrue($this->sessionData['two_factor_pending'] ?? null);
    }

    public function testSsoLoginClearsStaleForcedTwoFactorFlagWhenNotRequired(): void
    {
        $user  = $this->existingUser();
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findBySsoProvider')->willReturn($user);

        $settings = $this->stubSettings([
            'two_factor_forced_global' => '0',
            'sso_google_client_id'     => 'client-id',
            'sso_google_client_secret' => 'client-secret',
        ]);
        $session = $this->stubSession([
            'sso_state'          => 'test_state',
            'sso_provider'       => 'google',
            'two_factor_pending' => true,
        ]);
        $controller = $this->controller($settings, $session, $users, [
            'sub'            => 'google_123',
            'email'          => 'existing@example.com',
            'name'           => 'Existing User',
            'email_verified' => true,
        ]);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/callback/google')
            ->withQueryParams(['state' => 'test_state', 'code' => 'valid_code']);

        $controller->ssoCallback($request, new Response(), ['provider' => 'google']);

        self::assertArrayNotHasKey('two_factor_pending', $this->sessionData);
    }

    private function googleLogin(UserRepositoryInterface $users, bool $emailVerified, array $settings = []): void
    {
        $controller = $this->controller($this->stubSettings($settings + [
            'sso_registration_enabled' => '1',
            'sso_reg_provider_google'  => '1',
            'sso_google_client_id'     => 'client-id',
            'sso_google_client_secret' => 'client-secret',
        ]), $this->stubSession(['sso_state' => 'test_state', 'sso_provider' => 'google']), $users, [
            'sub'            => 'google_123',
            'email'          => 'existing@example.com',
            'name'           => 'Existing User',
            'email_verified' => $emailVerified,
        ]);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/sso/callback/google')
            ->withQueryParams(['state' => 'test_state', 'code' => 'valid_code']);

        $controller->ssoCallback($request, new Response(), ['provider' => 'google']);
    }

    public function testPasswordOfAnUnconfirmedAccountEndsEvenIfTheAccountWasUsed(): void
    {
        $user = new User(new Email('existing@example.com'), 'password_of_a_stranger', 'Stranger');
        $user->setId(10);
        $user->recordLogin();
        $version = $user->getSessionVersion();
        $users   = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn($user);

        $this->googleLogin($users, true);

        self::assertNotSame('password_of_a_stranger', $user->getPassword());
        self::assertGreaterThan($version, $user->getSessionVersion());
        self::assertNotNull($user->getEmailVerifiedAt());
        self::assertSame(10, $this->sessionData['user_id'] ?? null);
    }

    public function testASuspendedUnconfirmedAccountStaysSuspended(): void
    {
        $user = new User(new Email('existing@example.com'), 'x', 'Suspended');
        $user->setId(10);
        $user->setIsActive(false);
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn($user);

        $this->googleLogin($users, true);

        self::assertFalse($user->isActive());
        self::assertArrayNotHasKey('user_id', $this->sessionData);
    }

    public function testANewAccountIsOnlyConfirmedWhenTheProviderVouchesForTheAddress(): void
    {
        foreach ([true, false] as $verified) {
            $saved = null;
            $users = $this->createStub(UserRepositoryInterface::class);
            $users->method('findByEmail')->willReturn(null);
            $users->method('save')->willReturnCallback(static function (User $user) use (&$saved): User {
                $user->setId(11);

                return $saved = $user;
            });

            $this->googleLogin($users, $verified);

            self::assertInstanceOf(User::class, $saved);
            self::assertSame($verified, $saved->getEmailVerifiedAt() !== null);
            self::assertSame($verified, $saved->getVerificationToken() === null);
        }
    }

    private function existingUser(): User
    {
        $user = new User(new Email('existing@example.com'), 'password_hash', 'Existing User');
        $user->setId(10);
        $user->setEmailVerifiedAt(new \DateTimeImmutable('2026-01-01'));

        return $user;
    }
}
