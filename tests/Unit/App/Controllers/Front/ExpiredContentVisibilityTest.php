<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\App\Controllers\Front;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use ValeApp\App\Controllers\Front\PageController;
use ValeApp\App\Controllers\Front\PostController;
use ValeApp\Application\Content\BlogFeedService;
use ValeApp\Application\Seo\SeoState;
use ValeApp\Domain\Comment\Repository\CommentRepositoryInterface;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\CategoryRepositoryInterface;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Content\Repository\TagRepositoryInterface;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;

final class ExpiredContentVisibilityTest extends TestCase
{
    private function renderingTwigStub(): Twig
    {
        $environment = new Environment(new ArrayLoader([
            'errors/404.twig' => 'Not found',
            'page.twig'       => 'Page',
        ]));

        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($environment);
        $twig->method('render')->willReturnCallback(
            static fn (ResponseInterface $response): ResponseInterface => $response,
        );

        return $twig;
    }

    private function expiredPage(string $contentType): Post
    {
        $page = new Post('Expired Item', new Slug('expired-item'), 1);
        $page->setId(10);
        $page->setContentType($contentType);
        $page->setStatus('published');
        $page->setExpiresAt(new \DateTimeImmutable('-1 hour'));

        return $page;
    }

    public function testPageControllerReturns404ForExpiredPage(): void
    {
        $page = $this->expiredPage('page');

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findBySlug')->willReturn($page);

        $controller = new PageController(
            $this->renderingTwigStub(),
            $posts,
            $this->createStub(SeoMetaRepositoryInterface::class),
            new SeoState(),
        );

        $request  = (new ServerRequestFactory())->createServerRequest('GET', '/expired-item');
        $response = $controller->show($request, (new ResponseFactory())->createResponse(), ['slug' => 'expired-item']);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testPostControllerReturns404ForExpiredPost(): void
    {
        $post = $this->expiredPage('post');

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findBySlug')->willReturn($post);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $default,
        );

        $controller = new PostController(
            $this->renderingTwigStub(),
            $posts,
            $this->createStub(CommentRepositoryInterface::class),
            $settings,
            $this->createStub(UserRepositoryInterface::class),
            $this->createStub(SessionManager::class),
            $this->createStub(CategoryRepositoryInterface::class),
            $this->createStub(TagRepositoryInterface::class),
            $this->createStub(SeoMetaRepositoryInterface::class),
            new SeoState(),
            new BlogFeedService($posts, $this->createStub(MediaRepositoryInterface::class), 'http://example.test'),
            $this->createStub(ContentTypeRepositoryInterface::class),
            $this->createStub(SubscriberRepositoryInterface::class),
        );

        $request  = (new ServerRequestFactory())->createServerRequest('GET', '/blog/expired-item');
        $request  = $request->withAttribute('locale', null);
        $response = $controller->show($request, (new ResponseFactory())->createResponse(), ['slug' => 'expired-item']);

        self::assertSame(404, $response->getStatusCode());
    }
}
