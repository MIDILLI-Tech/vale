<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditShopFront;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use ValeApp\App\Controllers\Front\PostController;
use ValeApp\Application\Content\BlogFeedService;
use ValeApp\Application\Seo\SeoState;
use ValeApp\Domain\Comment\Repository\CommentRepositoryInterface;
use ValeApp\Domain\Content\Entity\Category;
use ValeApp\Domain\Content\Entity\ContentType;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Entity\Tag;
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

final class PostControllerAuditTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $defaultSettings = [
        'multi_language_content'           => '0',
        'i18n_display_originals_fallback'  => '1',
        'i18n_fallback_content_notice'     => '1',
        'default_locale'                   => 'en',
        'routing_blog_prefix'              => '/blog',
        'routing_page_prefix'              => '',
        'routing_login_prefix'             => '/login',
        'routing_category_prefix'          => '/category',
        'routing_tag_prefix'               => '/tag',
        'comments_enabled'                 => '1',
        'allow_comment_editing'            => '1',
        'comments_per_page'                => '5',
        'comment_captcha_type'             => 'none',
        'custom_content_types_enabled'     => '0',
        'blog_rss_enabled'                 => '1',
    ];

    /** @param array<string, mixed> $settings @param array<string, object> $stubs */
    private function makeController(array $settings = [], array $stubs = [], string $locale = 'en'): PostController
    {
        $env = new Environment(new ArrayLoader([
            'post.twig'       => 'Post',
            'page.twig'       => 'Page',
            'blog.twig'       => 'Blog',
            'errors/404.twig' => 'Not found',
            'errors/403.twig' => 'Forbidden',
        ]));
        $env->addGlobal('current_locale', $locale);

        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);
        $twig->method('render')->willReturnCallback(
            static fn ($response) => $response,
        );

        $posts        = $stubs['posts']    ?? $this->createStub(PostRepositoryInterface::class);
        $comments     = $stubs['comments'] ?? $this->createStub(CommentRepositoryInterface::class);
        $settingsRepo = $this->createStub(DbalSettingsRepository::class);
        $map          = $settings + $this->defaultSettings;
        $settingsRepo->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $map) ? $map[$key] : $default,
        );

        return new PostController(
            $twig,
            $posts,
            $comments,
            $settingsRepo,
            $stubs['users']      ?? $this->createStub(UserRepositoryInterface::class),
            $stubs['session']    ?? $this->createStub(SessionManager::class),
            $stubs['categories'] ?? $this->createStub(CategoryRepositoryInterface::class),
            $stubs['tags']       ?? $this->createStub(TagRepositoryInterface::class),
            $stubs['seoMeta']    ?? $this->createStub(SeoMetaRepositoryInterface::class),
            new SeoState(),
            new BlogFeedService(
                $posts,
                $stubs['media'] ?? $this->createStub(MediaRepositoryInterface::class),
                'http://localhost',
            ),
            $stubs['contentTypes'] ?? $this->createStub(ContentTypeRepositoryInterface::class),
            $stubs['subscribers']  ?? $this->createStub(SubscriberRepositoryInterface::class),
        );
    }

    private function publishedPost(string $slug = 'hello', string $language = 'en'): Post
    {
        $post = new Post('Hello', new Slug($slug), 1);
        $post->setId(5);
        $post->setContentType('post');
        $post->setStatus('published');
        $post->setLanguage($language);

        return $post;
    }

    public function testPreviewDoesNotRaiseUndefinedVariableWarning(): void
    {
        $post = $this->publishedPost('draft-post');
        $post->setStatus('draft');

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findById')->willReturn($post);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(static function (string $key, mixed $default = null): mixed {
            return match ($key) {
                'user_id'          => 7,
                'user_role'        => 'super_admin',
                'user_permissions' => [],
                default            => $default,
            };
        });

        $controller = $this->makeController([], ['posts' => $posts, 'session' => $session]);

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;
            return true;
        });
        try {
            $response = $controller->preview(
                (new ServerRequestFactory())->createServerRequest('GET', '/preview/post/5'),
                (new ResponseFactory())->createResponse(),
                ['id' => '5'],
            );
        } finally {
            restore_error_handler();
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $warnings);
    }

    public function testPreviewRedirectsUseConfiguredLoginPrefix(): void
    {
        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);

        $controller = $this->makeController(['routing_login_prefix' => '/signin'], ['session' => $session]);

        $preview = $controller->preview(
            (new ServerRequestFactory())->createServerRequest('GET', '/preview/post/5'),
            (new ResponseFactory())->createResponse(),
            ['id' => '5'],
        );
        $previewPage = $controller->previewPage(
            (new ServerRequestFactory())->createServerRequest('GET', '/preview/page/5'),
            (new ResponseFactory())->createResponse(),
            ['id' => '5'],
        );

        self::assertSame(302, $preview->getStatusCode());
        self::assertStringContainsString('/signin', $preview->getHeaderLine('Location'));
        self::assertSame(302, $previewPage->getStatusCode());
        self::assertStringContainsString('/signin', $previewPage->getHeaderLine('Location'));
    }

    public function testShowPageReturns404WhenLanguageFallbackIsDisabled(): void
    {
        $page = $this->publishedPost('seite', 'de');
        $page->setContentType('page');

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findPageByPath')->willReturnCallback(
            static fn (string $path, ?string $language = null): ?Post => $language === 'en' ? null : $page,
        );
        $posts->method('findTranslations')->willReturn([]);

        $controller = $this->makeController([
            'multi_language_content'          => '1',
            'i18n_display_originals_fallback' => '0',
        ], ['posts' => $posts], 'en');

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/seite')
            ->withAttribute('locale', 'en');
        $response = $controller->showPage($request, (new ResponseFactory())->createResponse(), ['path' => 'seite']);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testByCategoryReturns404WhenLanguageFallbackIsDisabled(): void
    {
        $category = new Category('News', new Slug('news'));
        $category->setId(3);
        $category->setLanguage('en');

        $categories = $this->createStub(CategoryRepositoryInterface::class);
        $categories->method('findBySlug')->willReturn($category);
        $categories->method('findTranslations')->willReturn([]);

        $controller = $this->makeController([
            'multi_language_content'          => '1',
            'i18n_display_originals_fallback' => '0',
        ], ['categories' => $categories], 'tr');

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/tr/category/news')
            ->withAttribute('locale', 'tr');
        $response = $controller->byCategory($request, (new ResponseFactory())->createResponse(), [
            'slug' => 'news',
            'type' => 'post',
        ]);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testByTagReturns404WhenLanguageFallbackIsDisabled(): void
    {
        $tag = new Tag('Tech', new Slug('tech'));
        $tag->setId(4);
        $tag->setLanguage('en');

        $tags = $this->createStub(TagRepositoryInterface::class);
        $tags->method('findBySlug')->willReturn($tag);
        $tags->method('findTranslations')->willReturn([]);

        $controller = $this->makeController([
            'multi_language_content'          => '1',
            'i18n_display_originals_fallback' => '0',
        ], ['tags' => $tags], 'tr');

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/tr/tag/tech')
            ->withAttribute('locale', 'tr');
        $response = $controller->byTag($request, (new ResponseFactory())->createResponse(), [
            'slug' => 'tech',
            'type' => 'post',
        ]);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testFeedAcceptsArrayQueryParamsWithoutWarnings(): void
    {
        $controller = $this->makeController();

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;
            return true;
        });
        try {
            $request = (new ServerRequestFactory())
                ->createServerRequest('GET', '/blog/feed.xml')
                ->withQueryParams(['category' => ['news'], 'tag' => ['tech']]);
            $response = $controller->feed($request, (new ResponseFactory())->createResponse());
        } finally {
            restore_error_handler();
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $warnings);
    }

    public function testIndexAndShowClampHugePageNumbers(): void
    {
        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturn([]);
        $posts->method('count')->willReturn(0);
        $posts->method('findBySlug')->willReturn($this->publishedPost('hello'));

        $controller = $this->makeController([], ['posts' => $posts]);

        $indexRequest = (new ServerRequestFactory())
            ->createServerRequest('GET', '/blog')
            ->withQueryParams(['page' => (string) PHP_INT_MAX]);
        $indexResponse = $controller->index($indexRequest, (new ResponseFactory())->createResponse());
        self::assertSame(200, $indexResponse->getStatusCode());

        $showRequest = (new ServerRequestFactory())
            ->createServerRequest('GET', '/blog/hello')
            ->withQueryParams(['cpage' => (string) PHP_INT_MAX])
            ->withAttribute('locale', null);
        $showResponse = $controller->show($showRequest, (new ResponseFactory())->createResponse(), ['slug' => 'hello']);
        self::assertSame(200, $showResponse->getStatusCode());
    }

    public function testIndexDoesNotRedirectToPageOrInactiveContentTypes(): void
    {
        $pageType = ContentType::fromRow([
            'id' => 1, 'name' => 'Page', 'slug' => 'page', 'is_system' => true, 'is_active' => true,
        ]);
        $inactiveType = ContentType::fromRow([
            'id' => 2, 'name' => 'Events', 'slug' => 'events', 'is_system' => false, 'is_active' => false,
        ]);

        $contentTypes = $this->createStub(ContentTypeRepositoryInterface::class);
        $contentTypes->method('findBySlug')->willReturnCallback(
            static fn (Slug $slug): ?ContentType => match ((string) $slug) {
                'page'   => $pageType,
                'events' => $inactiveType,
                default  => null,
            },
        );

        $controller = $this->makeController([], ['contentTypes' => $contentTypes]);

        foreach (['page', 'events'] as $contentType) {
            $request = (new ServerRequestFactory())
                ->createServerRequest('GET', '/blog')
                ->withQueryParams(['content_type' => $contentType, 'search' => 'news']);
            $response = $controller->index($request, (new ResponseFactory())->createResponse());
            self::assertSame(200, $response->getStatusCode(), $contentType);
        }
    }
}
