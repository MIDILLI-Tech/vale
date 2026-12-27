<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\ForgotPasswordController;
use ValeApp\Application\Mail\MailService;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class ForgotPasswordAuditTest extends TestCase
{
    public function testResetEmailUsesConfiguredResetPasswordPrefix(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement(
            'CREATE TABLE vl_password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, token_hash TEXT NOT NULL,'
            . ' expires_at TEXT NOT NULL, created_at TEXT NULL, used_at TEXT NULL)'
        );

        $contexts = [];
        $env      = $this->createStub(\Twig\Environment::class);
        $env->method('render')->willReturnCallback(function (string $template, array $context = []) use (&$contexts): string {
            $contexts[] = ['template' => $template, 'context' => $context];
            return '<p>mail</p>';
        });
        $env->method('addGlobal')->willReturn(true);
        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);
        $twig->method('render')->willReturnCallback(static fn ($response) => $response);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'routing_reset_password_prefix' ? '/yeni-sifre' : $default,
        );

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(static fn (string $text): string => $text);
        $translator->method('getLocale')->willReturn('en');

        $themeManager = $this->createStub(ThemeManager::class);
        $themeManager->method('getColorVariablesSchema')->willReturn([]);
        $themeManager->method('resolveColorVariables')->willReturn([]);

        $mail = new MailService(
            $this->createStub(MailInterface::class),
            $twig,
            $settings,
            $translator,
            $themeManager,
        );

        $user = new User(new Email('reader@example.com'), 'hash', 'Reader');
        $user->setId(5);
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn($user);

        $controller = new ForgotPasswordController(
            $twig,
            $db,
            $users,
            $mail,
            $settings,
            $this->createStub(SessionManager::class),
            new PasswordHasher(PASSWORD_BCRYPT, 4),
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/forgot-password')
            ->withParsedBody(['email' => 'reader@example.com']);

        $controller->sendReset($request, (new ResponseFactory())->createResponse());

        $resetUrl = null;
        foreach ($contexts as $mailContext) {
            if ($mailContext['template'] === 'mail/password-reset.twig') {
                $resetUrl = $mailContext['context']['reset_url'] ?? null;
            }
        }

        self::assertIsString($resetUrl);
        self::assertStringContainsString('/yeni-sifre/', $resetUrl);
        self::assertStringNotContainsString('/reset-password/', $resetUrl);
    }
}
