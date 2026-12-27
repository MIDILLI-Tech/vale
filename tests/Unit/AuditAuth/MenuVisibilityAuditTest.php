<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use ValeApp\App\Middleware\LocaleMiddleware;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Menu\Entity\Menu;
use ValeApp\Domain\Menu\Entity\MenuItem;
use ValeApp\Domain\Menu\Repository\MenuRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class MenuVisibilityAuditTest extends TestCase
{
    protected function setUp(): void
    {
        foreach ([Translator::class, DbalSettingsRepository::class] as $class) {
            (new \ReflectionProperty($class, 'instance'))->setValue(null, null);
        }
    }

    protected function tearDown(): void
    {
        foreach ([Translator::class, DbalSettingsRepository::class] as $class) {
            (new \ReflectionProperty($class, 'instance'))->setValue(null, null);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function renderMenu(MenuItem $item, ?Post $post = null, ?Product $product = null): array
    {
        $translator = $this->createStub(Translator::class);
        $translator->method('getSupportedLocales')->willReturn(['en']);
        $translator->method('getLocale')->willReturn('en');
        (new \ReflectionProperty(Translator::class, 'instance'))->setValue(null, $translator);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'multi_language_content' => '0',
                    'shop_enabled'           => '1',
                    'subscriptions_enabled'  => '1',
                    default                  => $default,
                };
            },
        );
        (new \ReflectionProperty(DbalSettingsRepository::class, 'instance'))->setValue(null, $settings);

        $captured = [];
        $env      = $this->createStub(\Twig\Environment::class);
        $env->method('addGlobal')->willReturnCallback(function (string $name, mixed $value) use (&$captured): void {
            $captured[$name] = $value;
        });
        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);

        $menu  = Menu::fromRow(['id' => 1, 'name' => 'Main', 'slug' => 'main', 'location' => 'primary']);
        $menus = $this->createStub(MenuRepositoryInterface::class);
        $menus->method('findAllByLocation')->willReturnCallback(
            static fn (string $location): array => $location === 'primary' ? [$menu] : [],
        );
        $menus->method('findItemsByMenuId')->willReturn([$item]);

        $themeManager = $this->createStub(ThemeManager::class);
        $themeManager->method('getDefinedMenus')->willReturn([]);

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findById')->willReturnCallback(static fn (int $id): ?Post => $id === 99 ? $post : null);

        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturnCallback(static fn (int $id): ?Product => $id === 77 ? $product : null);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);
        $session->method('has')->willReturn(false);

        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(200));

        $middleware = new LocaleMiddleware(
            $translator,
            $settings,
            $session,
            $twig,
            $menus,
            $themeManager,
            $this->createStub(UserRepositoryInterface::class),
            $posts,
            null,
            $products,
        );

        $middleware->process(
            (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/'),
            $handler,
        );

        return $captured;
    }

    public function testExpiredPostReferencedByMenuIsHidden(): void
    {
        $item = new MenuItem(1, 'Old Post');
        $item->setType('post');
        $item->setReferenceId(99);
        $item->setUrl('/blog/old-post');

        $post = new Post('Old Post', new Slug('old-post'), 1);
        $post->setStatus('published');
        $post->setExpiresAt(new \DateTimeImmutable('-1 hour'));

        $captured = $this->renderMenu($item, $post);

        self::assertSame([], $captured['menu_primary'] ?? null);
    }

    public function testExpiredProductReferencedByMenuIsHidden(): void
    {
        $item = new MenuItem(1, 'Old Product');
        $item->setType('product');
        $item->setReferenceId(77);
        $item->setUrl('/shop/old-product');

        $product = new Product('Old Product', new Slug('old-product'));
        $product->setStatus('published');
        $product->setExpiresAt(new \DateTimeImmutable('-1 day'));

        $captured = $this->renderMenu($item, null, $product);

        self::assertSame([], $captured['menu_primary'] ?? null);
    }
}
