<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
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

final class AuthControllerAuditTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $sessionData = [];

    /** @var list<array{template: string, context: array<string, mixed>}> */
    private array $mailContexts = [];

    /** @var list<array{template: string, status: int, data: array<string, mixed>}> */
    private array $renders = [];

    private Twig $twig;

    protected function setUp(): void
    {
        // site_url() reads the last repository another test has built.
        (new \ReflectionClass(DbalSettingsRepository::class))->setStaticPropertyValue('instance', null);

        $this->sessionData  = [];
        $this->mailContexts = [];
        $this->renders      = [];

        $env = $this->createStub(\Twig\Environment::class);
        $env->method('render')->willReturnCallback(function (string $template, array $context = []): string {
            $this->mailContexts[] = ['template' => $template, 'context' => $context];
            return '<p>mail</p>';
        });
        $env->method('addGlobal')->willReturn(true);

        $this->twig = $this->createStub(Twig::class);
        $this->twig->method('getEnvironment')->willReturn($env);
        $this->twig->method('render')->willReturnCallback(function ($response, string $template, array $data = []) {
            $this->renders[] = ['template' => $template, 'status' => $response->getStatusCode(), 'data' => $data];
            return $response;
        });
    }

    /**
     * @param array<string, string|null> $settings
     */
    private function settings(array $settings): DbalSettingsRepository
    {
        $stub = $this->createStub(DbalSettingsRepository::class);
        $stub->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $settings) ? $settings[$key] : $default,
        );
        return $stub;
    }

    private function session(): SessionManager
    {
        $session = $this->createStub(SessionManager::class);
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
        $mailer = $this->createStub(MailInterface::class);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $default);

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(static fn (string $text): string => $text);
        $translator->method('getLocale')->willReturn('en');

        $themeManager = $this->createStub(ThemeManager::class);
        $themeManager->method('getColorVariablesSchema')->willReturn([]);
        $themeManager->method('resolveColorVariables')->willReturn([]);

        return new MailService($mailer, $this->twig, $settings, $translator, $themeManager);
    }

    private function controller(
        ?DbalSettingsRepository $settings = null,
        ?SessionManager $session = null,
        ?UserRepositoryInterface $users = null,
    ): AuthController {
        $settings ??= $this->settings([]);
        $session  ??= $this->session();
        $users    ??= $this->createStub(UserRepositoryInterface::class);

        $hasher         = new PasswordHasher(PASSWORD_BCRYPT, 4);
        $loginUseCase   = new LoginUseCase(
            $users,
            $hasher,
            $session,
            $this->createStub(RoleRepositoryInterface::class),
            new RateLimiter(sys_get_temp_dir() . '/vl_auth_audit_' . bin2hex(random_bytes(4))),
            $settings,
        );
        $logoutUseCase   = new LogoutUseCase($session);
        $registerUseCase = new RegisterUseCase(
            $users,
            $this->createStub(SubscriberRepositoryInterface::class),
            $hasher,
            $this->createStub(EventDispatcherInterface::class),
        );

        return new AuthController(
            $this->twig,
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
        );
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function disabledRegistrationSettings(): array
    {
        return [
            'registration disabled'       => [['registration_enabled' => '0', 'email_registration_enabled' => '1']],
            'email registration disabled' => [['registration_enabled' => '1', 'email_registration_enabled' => '0']],
        ];
    }

    /** @param array<string, string> $settings */
    #[DataProvider('disabledRegistrationSettings')]
    public function testRegistrationPostIsRejectedWhenRegistrationIsDisabled(array $settings): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn(null);
        $users->expects(self::never())->method('save');

        $controller = $this->controller($this->settings($settings + ['register_captcha_type' => 'none']), null, $users);
        $request    = (new ServerRequestFactory())->createServerRequest('POST', '/register')->withParsedBody([
            'name'                  => 'New User',
            'email'                 => 'new@example.com',
            'password'              => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ]);

        $response = $controller->register($request, (new ResponseFactory())->createResponse());

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('errors/feature-disabled.twig', $this->renders[0]['template'] ?? null);
    }

    public function testVerificationEmailUsesConfiguredVerifyEmailPrefix(): void
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn(null);
        $users->method('save')->willReturnCallback(static fn (User $user): User => $user);

        $controller = $this->controller($this->settings([
            'registration_enabled'        => '1',
            'email_registration_enabled'  => '1',
            'registration_verify_email'   => '1',
            'routing_verify_email_prefix' => '/dogrula',
            'register_captcha_type'       => 'none',
        ]), null, $users);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/register')->withParsedBody([
            'name'                  => 'New User',
            'email'                 => 'new@example.com',
            'password'              => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ]);

        $controller->register($request, (new ResponseFactory())->createResponse());

        $verifyUrl = null;
        foreach ($this->mailContexts as $mail) {
            if ($mail['template'] === 'mail/email-verify.twig') {
                $verifyUrl = $mail['context']['verify_url'] ?? null;
            }
        }

        self::assertIsString($verifyUrl);
        self::assertStringContainsString('/dogrula', $verifyUrl);
        self::assertStringNotContainsString('/verify-email', $verifyUrl);
    }

    public function testTwoFactorChallengeRedirectUsesConfiguredLoginPrefix(): void
    {
        $controller = $this->controller($this->settings(['routing_login_prefix' => '/giris']));
        $request    = (new ServerRequestFactory())->createServerRequest('GET', '/giris/two-factor');

        $response = $controller->showTwoFactorChallenge($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertStringEndsWith('/giris', $response->getHeaderLine('Location'));
    }

    public function testRegisterSuccessRedirectUsesConfiguredLoginPrefix(): void
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn(null);
        $users->method('save')->willReturnCallback(static fn (User $user): User => $user);

        $controller = $this->controller($this->settings([
            'registration_enabled'       => '1',
            'email_registration_enabled' => '1',
            'registration_verify_email'  => '0',
            'routing_login_prefix'       => '/giris',
            'register_captcha_type'      => 'none',
        ]), null, $users);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/register')->withParsedBody([
            'name'                  => 'New User',
            'email'                 => 'new@example.com',
            'password'              => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ]);

        $response = $controller->register($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertStringStartsWith('/giris', $response->getHeaderLine('Location'));
    }
}
