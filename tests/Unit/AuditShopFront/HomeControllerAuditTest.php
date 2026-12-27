<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditShopFront;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use ValeApp\App\Controllers\Front\HomeController;
use ValeApp\App\Controllers\Front\ShopController;
use ValeApp\Application\Seo\SeoState;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\CategoryRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Content\Repository\TagRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;

final class HomeControllerAuditTest extends TestCase
{
    /** @param array<string, mixed> $settings @param array<string, object> $stubs */
    private function makeController(array $settings, array $stubs = [], ?array &$captured = null): HomeController
    {
        $env = new Environment(new ArrayLoader([
            'blog.twig' => 'Blog',
            'home.twig' => 'Home',
            'page.twig' => 'Page',
        ]));
        $env->addGlobal('current_locale', 'en');

        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);
        $twig->method('render')->willReturnCallback(
            static function ($response, string $template, array $data = []) use (&$captured) {
                $captured = $data;
                return $response;
            },
        );

        $settingsRepo = $this->createStub(DbalSettingsRepository::class);
        $map          = $settings + [
            'show_on_front'                    => 'posts',
            'blog_enabled'                     => '1',
            'posts_per_page'                   => '10',
            'multi_language_content'           => '0',
            'i18n_display_originals_fallback'  => '1',
            'i18n_fallback_content_notice'     => '1',
            'default_locale'                   => 'en',
            'routing_blog_prefix'              => '/blog',
            'routing_page_prefix'              => '',
        ];
        $settingsRepo->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $map) ? $map[$key] : $default,
        );

        $posts = $stubs['posts'] ?? $this->createStub(PostRepositoryInterface::class);
        if (!isset($stubs['posts'])) {
            $posts->method('findAll')->willReturn([]);
            $posts->method('count')->willReturn(0);
        }
        $categories = $stubs['categories'] ?? $this->createStub(CategoryRepositoryInterface::class);
        if (!isset($stubs['categories'])) {
            $categories->method('findAll')->willReturn([]);
        }
        $tags = $stubs['tags'] ?? $this->createStub(TagRepositoryInterface::class);
        if (!isset($stubs['tags'])) {
            $tags->method('findAllWithUsageCount')->willReturn([]);
        }
        $seoMeta = $stubs['seoMeta'] ?? $this->createStub(SeoMetaRepositoryInterface::class);
        if (!isset($stubs['seoMeta'])) {
            $seoMeta->method('findByEntity')->willReturn(null);
        }

        $shop = (new \ReflectionClass(ShopController::class))->newInstanceWithoutConstructor();

        return new HomeController(
            $twig,
            $settingsRepo,
            $posts,
            $categories,
            $tags,
            $seoMeta,
            $stubs['users'] ?? $this->createStub(UserRepositoryInterface::class),
            new SeoState(),
            $shop,
            $stubs['session']     ?? $this->createStub(SessionManager::class),
            $stubs['subscribers'] ?? $this->createStub(SubscriberRepositoryInterface::class),
        );
    }

    private function page(int $id = 5, string $language = 'en'): Post
    {
        $page = new Post('Home', new Slug('home'), 1);
        $page->setId($id);
        $page->setContentType('page');
        $page->setStatus('published');
        $page->setLanguage($language);

        return $page;
    }

    public function testZeroPostsPerPageDoesNotCrashBlogHome(): void
    {
        $controller = $this->makeController([
            'show_on_front'  => 'posts',
            'blog_enabled'   => '1',
            'posts_per_page' => '0',
        ]);

        $response = $controller->index(
            (new ServerRequestFactory())->createServerRequest('GET', '/'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testExpiredTranslationDoesNotHideFallbackNotice(): void
    {
        $page        = $this->page(5, 'de');
        $translation = $this->page(6, 'en');
        $translation->setExpiresAt(new \DateTimeImmutable('-1 hour'));

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findById')->willReturn($page);
        $posts->method('findTranslations')->willReturn([$translation]);
        $posts->method('findAll')->willReturn([]);
        $posts->method('count')->willReturn(0);

        $captured   = [];
        $controller = $this->makeController([
            'show_on_front'                   => 'page',
            'homepage_page_id'                => '5',
            'multi_language_content'          => '1',
            'i18n_display_originals_fallback' => '1',
            'i18n_fallback_content_notice'    => '1',
        ], ['posts' => $posts], $captured);

        $controller->index(
            (new ServerRequestFactory())->createServerRequest('GET', '/'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertTrue($captured['is_fallback_lang'] ?? false);
    }

    public function testHugePageNumberDoesNotCrashBlogHome(): void
    {
        $controller = $this->makeController(['show_on_front' => 'posts', 'blog_enabled' => '1']);
        $request    = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withQueryParams(['page' => (string) PHP_INT_MAX]);
        $response = $controller->index($request, (new ResponseFactory())->createResponse());

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRestrictedHomepagePagePassesMembershipAccessToTemplate(): void
    {
        $page = $this->page(5, 'en');
        $page->setAccessTags(['pro-plan']);

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findById')->willReturn($page);
        $posts->method('findTranslations')->willReturn([]);
        $posts->method('findAll')->willReturn([]);
        $posts->method('count')->willReturn(0);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);

        $captured   = [];
        $controller = $this->makeController([
            'show_on_front'          => 'page',
            'homepage_page_id'       => '5',
            'multi_language_content' => '0',
        ], ['posts' => $posts, 'session' => $session], $captured);

        $controller->index(
            (new ServerRequestFactory())->createServerRequest('GET', '/'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertArrayHasKey('has_access', $captured);
        self::assertFalse($captured['has_access']);
        self::assertSame(['pro-plan'], $captured['access_tags'] ?? null);
    }
}
