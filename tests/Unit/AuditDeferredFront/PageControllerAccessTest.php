<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredFront;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\PageController;
use ValeApp\Application\Seo\SeoState;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Session\SessionManager;

final class PageControllerAccessTest extends TestCase
{
    /** @param string[] $subscriberTags @return array{0: PageController, 1: \ArrayObject} */
    private function controller(array $subscriberTags, ?int $userId = 7): array
    {
        $page = new Post('VIP Page', new Slug('vip-page'), 1);
        $page->setId(20);
        $page->setContentType('page');
        $page->setStatus('published');
        $page->setAccessTags(['pro-plan']);

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findBySlug')->willReturn($page);

        $captured = new \ArrayObject();
        $twig     = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            static function ($response, string $template, array $context = []) use ($captured) {
                $captured['context']  = $context;
                $captured['template'] = $template;
                return $response;
            },
        );

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'user_id' ? $userId : $default,
        );

        $subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $subscribers->method('findByUserId')->willReturnCallback(static function (int $id) use ($subscriberTags): ?Subscriber {
            if ($id !== 7) {
                return null;
            }
            $subscriber = new Subscriber('member@example.com', 'tok');
            $subscriber->setTags($subscriberTags);
            return $subscriber;
        });

        $controller = new PageController(
            $twig,
            $posts,
            $this->createStub(SeoMetaRepositoryInterface::class),
            new SeoState(),
            session: $session,
            subscribers: $subscribers,
        );

        return [$controller, $captured];
    }

    public function testRestrictedPageWithoutMembershipTagPassesNoAccess(): void
    {
        [$controller, $captured] = $this->controller([], 7);

        $response = $controller->show(
            (new ServerRequestFactory())->createServerRequest('GET', '/vip-page'),
            (new ResponseFactory())->createResponse(),
            ['slug' => 'vip-page'],
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('page.twig', $captured['template'] ?? null);
        self::assertFalse($captured['context']['has_access'] ?? null);
        self::assertSame(['pro-plan'], $captured['context']['access_tags'] ?? null);
    }

    public function testRestrictedPageForGuestPassesNoAccess(): void
    {
        [$controller, $captured] = $this->controller(['pro-plan'], null);

        $controller->show(
            (new ServerRequestFactory())->createServerRequest('GET', '/vip-page'),
            (new ResponseFactory())->createResponse(),
            ['slug' => 'vip-page'],
        );

        self::assertFalse($captured['context']['has_access'] ?? null);
    }

    public function testRestrictedPageWithMembershipTagGrantsAccess(): void
    {
        [$controller, $captured] = $this->controller(['pro-plan'], 7);

        $controller->show(
            (new ServerRequestFactory())->createServerRequest('GET', '/vip-page'),
            (new ResponseFactory())->createResponse(),
            ['slug' => 'vip-page'],
        );

        self::assertTrue($captured['context']['has_access'] ?? null);
        self::assertSame(['pro-plan'], $captured['context']['access_tags'] ?? null);
    }
}
