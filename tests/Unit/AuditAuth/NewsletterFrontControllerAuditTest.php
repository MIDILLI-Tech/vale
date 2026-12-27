<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\NewsletterFrontController;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Newsletter\AutomationService;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\AutomationRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\CampaignRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class NewsletterFrontControllerAuditTest extends TestCase
{
    /** @param array<string, mixed> $sessionMap */
    private function controller(
        SubscriberRepositoryInterface $subscribers,
        array $sessionMap = [],
        ?DbalSettingsRepository $settings = null,
    ): NewsletterFrontController {
        $twig    = $this->createStub(Twig::class);
        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $sessionMap) ? $sessionMap[$key] : $default,
        );
        $session->method('has')->willReturnCallback(static fn (string $key): bool => array_key_exists($key, $sessionMap));

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(static fn (string $text): string => $text);
        $translator->method('getLocale')->willReturn('en');

        $settings ??= $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'mail_notification_newsletter-confirmation_customer' ? '0' : $default,
        );

        $mailer = $this->createStub(MailInterface::class);
        $mail   = new MailService($mailer, $twig, $settings, $translator, $this->createStub(ThemeManager::class));

        $automation = new AutomationService(
            $this->createStub(AutomationRepositoryInterface::class),
            $subscribers,
            $mailer,
            $this->createStub(OrderRepositoryInterface::class),
            'http://localhost',
        );

        return new NewsletterFrontController(
            $twig,
            $subscribers,
            $this->createStub(CampaignRepositoryInterface::class),
            $mail,
            $session,
            $automation,
            $translator,
            $settings,
            $this->createStub(PlanRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class),
        );
    }

    public function testSubscribeFailsClosedWhenNoNewsletterFormWasRendered(): void
    {
        $subscribers = $this->createMock(SubscriberRepositoryInterface::class);
        $subscribers->method('findByEmail')->willReturn(null);
        $subscribers->expects(self::never())->method('save');

        // Fresh session: the newsletter shortcode never ran, so no captcha type is stored.
        $controller = $this->controller($subscribers, []);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/newsletter/subscribe')
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withParsedBody(['email' => 'new@example.com']);

        $response = $controller->subscribe($request, (new ResponseFactory())->createResponse());

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertFalse($body['success']);
        self::assertStringContainsString('Incorrect captcha answer', (string) $body['message']);
    }

    public function testSubscribeMergesTagsForAlreadyActiveSubscriber(): void
    {
        $existing = new Subscriber('reader@example.com', 'abc123def456');
        $existing->setId(7);
        $existing->confirm();
        $existing->setTags(['old']);

        $saved       = null;
        $subscribers = $this->createMock(SubscriberRepositoryInterface::class);
        $subscribers->method('findByEmail')->willReturn($existing);
        $subscribers->expects(self::once())->method('save')
            ->willReturnCallback(static function (Subscriber $subscriber) use (&$saved): Subscriber {
                return $saved = $subscriber;
            });

        $controller = $this->controller($subscribers, ['newsletter_captcha_type' => 'disabled']);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/newsletter/subscribe')
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withParsedBody(['email' => 'reader@example.com', 'tag' => 'vip']);

        $response = $controller->subscribe($request, (new ResponseFactory())->createResponse());

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertTrue($body['success']);
        self::assertNotNull($saved);
        self::assertSame(['old', 'vip'], $saved->getTags());
        self::assertTrue($existing->isActive());
    }
}
