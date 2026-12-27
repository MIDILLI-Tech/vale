<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditShopFront;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use ValeApp\App\Controllers\Front\ShopController;
use ValeApp\Application\Seo\SeoState;
use ValeApp\Application\Shop\DeliveryEstimateService;
use ValeApp\Application\Shop\UnitPriceCalculator;
use ValeApp\Domain\Comment\Repository\CommentRepositoryInterface;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\CountryTaxRateRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductCategoryRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductPriceHistoryRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductVoteRepositoryInterface;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class ShopControllerAuditTest extends TestCase
{
    /** @param array<string, mixed> $settings @param array<string, object> $stubs */
    private function makeController(array $settings = [], array $stubs = []): ShopController
    {
        $env = new Environment(new ArrayLoader([
            'shop/index.twig'   => 'Shop',
            'shop/product.twig' => 'Product',
            'errors/404.twig'   => 'Not found',
        ]));
        $env->addGlobal('current_locale', 'en');

        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);
        $twig->method('render')->willReturnCallback(static fn ($response) => $response);

        $settingsRepo = $this->createStub(DbalSettingsRepository::class);
        $map          = $settings + [
            'multi_language_content'          => '0',
            'i18n_display_originals_fallback' => '1',
            'routing_shop_prefix'             => '/shop',
            'routing_cart_prefix'             => '/cart',
            'routing_checkout_prefix'         => '/checkout',
            'routing_login_prefix'            => '/login',
            'tax_regime'                      => 'normal_vat',
            'tax_rate'                        => '19',
        ];
        $settingsRepo->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $map) ? $map[$key] : $default,
        );

        $translator = $stubs['translator'] ?? $this->createStub(Translator::class);
        if (!isset($stubs['translator'])) {
            $translator->method('get')->willReturnCallback(
                static fn (string $text, array $params = [], ?string $locale = null): string => strtr($text, $params),
            );
        }

        $session = $stubs['session'] ?? $this->createStub(SessionManager::class);
        if (!isset($stubs['session'])) {
            $session->method('get')->willReturn(null);
        }

        $products = $stubs['products'] ?? $this->createStub(ProductRepositoryInterface::class);
        if (!isset($stubs['products'])) {
            $products->method('findVariationsByProductId')->willReturn([]);
            $products->method('findVariationsByProductIds')->willReturn([]);
            $products->method('findGalleryImageIds')->willReturn([]);
            $products->method('findByIds')->willReturn([]);
            $products->method('findTranslations')->willReturn([]);
        }

        $categories = $stubs['categories'] ?? $this->createStub(ProductCategoryRepositoryInterface::class);
        if (!isset($stubs['categories'])) {
            $categories->method('findAll')->willReturn([]);
        }

        $votes = $stubs['votes'] ?? $this->createStub(ProductVoteRepositoryInterface::class);
        if (!isset($stubs['votes'])) {
            $votes->method('getSummary')->willReturn(['average' => 0.0, 'count' => 0]);
            $votes->method('getSummaries')->willReturn([]);
            $votes->method('findByProductAndSession')->willReturn(null);
            $votes->method('findByProductIds')->willReturn([]);
        }

        $comments = $stubs['comments'] ?? $this->createStub(CommentRepositoryInterface::class);
        if (!isset($stubs['comments'])) {
            $comments->method('findByEntityPaginated')->willReturn([]);
            $comments->method('countByEntity')->willReturn(0);
        }

        $seoMeta = $stubs['seoMeta'] ?? $this->createStub(SeoMetaRepositoryInterface::class);
        if (!isset($stubs['seoMeta'])) {
            $seoMeta->method('findByEntity')->willReturn(null);
        }

        return new ShopController(
            $twig,
            $products,
            $categories,
            $votes,
            $comments,
            $session,
            $stubs['media'] ?? $this->createStub(MediaRepositoryInterface::class),
            $settingsRepo,
            $seoMeta,
            $stubs['taxRates'] ?? $this->createStub(CountryTaxRateRepositoryInterface::class),
            $translator,
            new SeoState(),
            $stubs['users']  ?? $this->createStub(UserRepositoryInterface::class),
            $stubs['orders'] ?? $this->createStub(OrderRepositoryInterface::class),
            new DeliveryEstimateService($settingsRepo),
            $stubs['subscribers'] ?? $this->createStub(SubscriberRepositoryInterface::class),
            new UnitPriceCalculator(),
            $this->createStub(ProductPriceHistoryRepositoryInterface::class),
        );
    }

    private function product(): Product
    {
        $product = new Product('Widget', new Slug('widget'));
        $product->setId(10);
        $product->setStatus('published');
        $product->setStockStatus('in_stock');
        $product->setPrice(10.0);

        return $product;
    }

    public function testAddToCartRejectsExternalRefererRedirect(): void
    {
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn(null);

        $controller = $this->makeController([], ['products' => $products]);
        $request    = (new ServerRequestFactory())
            ->createServerRequest('POST', '/cart/add')
            ->withHeader('Referer', 'https://evil.example/phish')
            ->withParsedBody(['product_id' => '999']);
        $response = $controller->addToCart($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/shop', $response->getHeaderLine('Location'));
    }

    public function testCartUpdateAndRemoveRedirectToConfiguredCartPrefix(): void
    {
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($this->product());
        $products->method('findVariationsByProductId')->willReturn([]);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(static function (string $key, mixed $default = null): mixed {
            return $key === 'cart' ? ['10' => ['qty' => 1, 'custom' => [], 'selected' => []]] : $default;
        });

        $controller = $this->makeController(
            ['routing_cart_prefix' => '/basket'],
            ['products' => $products, 'session' => $session],
        );

        $update = $controller->updateCart(
            (new ServerRequestFactory())->createServerRequest('POST', '/cart/update')
                ->withParsedBody(['cart_key' => '10', 'qty' => '2']),
            (new ResponseFactory())->createResponse(),
        );
        $remove = $controller->removeFromCart(
            (new ServerRequestFactory())->createServerRequest('POST', '/cart/remove')
                ->withParsedBody(['cart_key' => '10']),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame('/basket', $update->getHeaderLine('Location'));
        self::assertSame('/basket', $remove->getHeaderLine('Location'));
    }

    public function testAddToCartFlashLinkUsesConfiguredCartPrefix(): void
    {
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($this->product());

        $captured = '';
        $session  = $this->createMock(SessionManager::class);
        $session->method('get')->willReturn([]);
        $session->expects($this->atLeastOnce())->method('set');
        $session->expects($this->once())
            ->method('flash')
            ->with('success', $this->callback(static function (mixed $message) use (&$captured): bool {
                $captured = (string) $message;
                return true;
            }));

        $controller = $this->makeController(
            ['routing_cart_prefix' => '/basket'],
            ['products' => $products, 'session' => $session],
        );

        $controller->addToCart(
            (new ServerRequestFactory())->createServerRequest('POST', '/cart/add')
                ->withParsedBody(['product_id' => '10', 'qty' => '1']),
            (new ResponseFactory())->createResponse(),
        );

        self::assertStringContainsString('href="/basket"', $captured);
    }

    public function testPreviewRedirectsToConfiguredLoginPrefix(): void
    {
        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);

        $controller = $this->makeController(['routing_login_prefix' => '/signin'], ['session' => $session]);
        $response   = $controller->preview(
            (new ServerRequestFactory())->createServerRequest('GET', '/preview/product/10'),
            (new ResponseFactory())->createResponse(),
            ['id' => '10'],
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/signin', $response->getHeaderLine('Location'));
    }

    public function testIndexClampsHugePageNumber(): void
    {
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findAll')->willReturn([]);
        $products->method('count')->willReturn(0);

        $controller = $this->makeController([], ['products' => $products]);
        $request    = (new ServerRequestFactory())
            ->createServerRequest('GET', '/shop')
            ->withQueryParams(['page' => (string) PHP_INT_MAX]);
        $response = $controller->index($request, (new ResponseFactory())->createResponse());

        self::assertSame(200, $response->getStatusCode());
    }

    public function testShowClampsHugeCommentPageNumber(): void
    {
        $product  = $this->product();
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findBySlug')->willReturn($product);
        $products->method('findVariationsByProductId')->willReturn([]);
        $products->method('findGalleryImageIds')->willReturn([]);
        $products->method('findByIds')->willReturn([]);
        $products->method('findTranslations')->willReturn([]);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);
        $session->method('getId')->willReturn('sess');

        $controller = $this->makeController([], ['products' => $products, 'session' => $session]);
        $request    = (new ServerRequestFactory())
            ->createServerRequest('GET', '/shop/widget')
            ->withQueryParams(['cpage' => (string) PHP_INT_MAX])
            ->withAttribute('locale', null);
        $response = $controller->show($request, (new ResponseFactory())->createResponse(), ['slug' => 'widget']);

        self::assertSame(200, $response->getStatusCode());
    }
}
