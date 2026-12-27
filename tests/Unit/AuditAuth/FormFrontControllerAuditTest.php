<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\FormFrontController;
use ValeApp\Application\Form\FormAccessService;
use ValeApp\Application\Form\FormCaptchaService;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Form\Entity\Form;
use ValeApp\Domain\Form\Repository\FormRepositoryInterface;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Repository\WebhookRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\IpAnonymizer;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class FormFrontControllerAuditTest extends TestCase
{
    public function testExternalSubmissionRejectsTokenOfDeactivatedUser(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement(
            'CREATE TABLE vl_users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NULL, is_active INTEGER DEFAULT 1)'
        );
        $db->executeStatement(
            'CREATE TABLE vl_api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NULL, token TEXT NOT NULL,'
            . ' abilities TEXT NULL, expires_at TEXT NULL, last_used_at TEXT NULL, created_at TEXT NULL)'
        );
        foreach ([
            'CREATE TABLE vl_roles (id INTEGER PRIMARY KEY, slug TEXT)',
            'CREATE TABLE vl_user_roles (user_id INTEGER, role_id INTEGER)',
            'CREATE TABLE vl_role_permissions (role_id INTEGER, permission_id INTEGER)',
            'CREATE TABLE vl_permissions (id INTEGER PRIMARY KEY, slug TEXT)',
        ] as $table) {
            $db->executeStatement($table);
        }
        $db->insert('vl_roles', ['id' => 1, 'slug' => 'super_admin']);
        $db->insert('vl_user_roles', ['user_id' => 5, 'role_id' => 1]);
        $db->insert('vl_users', ['id' => 5, 'email' => 'former@example.com', 'is_active' => 0]);
        $db->insert('vl_api_tokens', [
            'user_id'   => 5,
            'name'      => 'Old token',
            'token'     => hash('sha256', 'deactivated-token'),
            'abilities' => 'submit:forms',
        ]);

        $form = new Form('External Form', new Slug('external'));
        $form->setId(10);
        $form->setEnabled(true);
        $form->setFields([]);
        $form->setSettings(['allow_external' => true, 'captcha_type' => 'none']);

        $forms = $this->createStub(FormRepositoryInterface::class);
        $forms->method('findBySlug')->willReturn($form);

        $twig     = $this->createStub(Twig::class);
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $default);
        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $default);
        $subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $translator  = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(static fn (string $text): string => $text);
        $translator->method('getLocale')->willReturn('en');
        $mail = new MailService(
            $this->createStub(MailInterface::class),
            $twig,
            $settings,
            $translator,
            $this->createStub(ThemeManager::class),
        );

        $controller = new FormFrontController(
            $twig,
            $forms,
            $mail,
            $session,
            $subscribers,
            $settings,
            $db,
            new IpAnonymizer(),
            new OutboundWebhookService($this->createStub(WebhookRepositoryInterface::class)),
            $this->createStub(EventDispatcherInterface::class),
            $translator,
            $this->createStub(UserRepositoryInterface::class),
            $this->createStub(PlanRepositoryInterface::class),
            new FormAccessService($session, $subscribers, $settings),
            new FormCaptchaService($forms, $settings),
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/form/external', ['REMOTE_ADDR' => '203.0.113.10'])
            ->withHeader('Authorization', 'Bearer deactivated-token')
            ->withParsedBody(['fields' => []]);

        $response = $controller->submitExternal($request, (new ResponseFactory())->createResponse(), ['slug' => 'external']);

        self::assertSame(401, $response->getStatusCode());
        self::assertNull($db->fetchOne('SELECT last_used_at FROM vl_api_tokens WHERE user_id = 5'));
    }
}
