<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAdminCommerce;

use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\ProductController;
use ValeApp\Application\Seo\SaveSeoMetaUseCase;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\ProductCategoryRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Cache\AdminSearchCache;
use ValeApp\Infrastructure\Content\RedirectService;
use ValeApp\Infrastructure\Content\SlugService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class ProductControllerValidationTest extends TestCase
{
    private ?Product $savedProduct = null;
    /** @var array<int, array<string, mixed>>|null */
    private ?array $savedVariations = null;
    /** @var array<string, mixed> */
    private array $flashes = [];

    /**
     * @param array<int, Product> $byId
     * @param array<int, Product[]> $translations
     */
    private function controller(array $byId = [], array $translations = []): ProductController
    {
        $this->savedProduct    = null;
        $this->savedVariations = null;
        $this->flashes         = [];

        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturnCallback(
            static fn (int $id): ?Product => $byId[$id] ?? null,
        );
        $products->method('findTranslations')->willReturnCallback(
            static fn (int $id): array => $translations[$id] ?? [],
        );
        $products->method('save')->willReturnCallback(function (Product $product): Product {
            if ($product->getId() === null) {
                $product->setId(101);
            }
            $this->savedProduct = $product;

            return $product;
        });
        $products->method('saveVariations')->willReturnCallback(function (int $productId, array $variations): void {
            $this->savedVariations = $variations;
        });
        $products->method('findVariationsByProductId')->willReturn([]);
        $products->method('findGalleryImageIds')->willReturn([]);
        $products->method('findDownloadFileIds')->willReturn([]);

        $slugService = $this->createStub(SlugService::class);
        $slugService->method('unique')->willReturn(new Slug('test-product'));
        $slugService->method('generate')->willReturn(new Slug('test-product'));

        $session = $this->createStub(SessionManager::class);
        $session->method('flash')->willReturnCallback(function (string $key, mixed $value = null): void {
            $this->flashes[$key] = $value;
        });

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(
            static fn (string $key, array $replacements = []): string => strtr($key, $replacements),
        );

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $default,
        );

        $plans = $this->createStub(PlanRepositoryInterface::class);
        $plans->method('findAll')->willReturn([]);

        return new ProductController(
            translator: $translator,
            twig: $this->createStub(Twig::class),
            products: $products,
            productCategories: $this->createStub(ProductCategoryRepositoryInterface::class),
            media: $this->createStub(MediaRepositoryInterface::class),
            slugService: $slugService,
            session: $session,
            settings: $settings,
            seoRepo: $this->createStub(SeoMetaRepositoryInterface::class),
            saveSeo: $this->createStub(SaveSeoMetaUseCase::class),
            redirects: $this->createStub(RedirectService::class),
            searchCache: new AdminSearchCache($this->createStub(CacheInterface::class)),
            plans: $plans,
            events: $this->createStub(EventDispatcherInterface::class),
        );
    }

    private function store(array $body, array $byId = [], array $translations = []): void
    {
        $request  = (new ServerRequestFactory())->createServerRequest('POST', '/admin/products')->withParsedBody($body);
        $response = $this->controller($byId, $translations)->store($request, (new ResponseFactory())->createResponse());
        self::assertSame(302, $response->getStatusCode());
    }

    private function update(int $id, array $body, array $byId = [], array $translations = []): void
    {
        $request  = (new ServerRequestFactory())->createServerRequest('PUT', '/admin/products/' . $id)->withParsedBody($body);
        $response = $this->controller($byId, $translations)->update($request, (new ResponseFactory())->createResponse(), ['id' => (string) $id]);
        self::assertSame(302, $response->getStatusCode());
    }

    /** @return array<string, mixed> */
    private function productBody(array $extra = []): array
    {
        return array_merge([
            'name'      => 'Widget',
            'language'  => 'en',
            'status'    => 'draft',
            'price'     => '10',
        ], $extra);
    }

    public function testUpdateRejectsSelfTranslation(): void
    {
        $product = new Product('Produkt', new Slug('produkt'));
        $product->setId(5);
        $product->setLanguage('de');

        $this->update(5, $this->productBody([
            'name'           => 'Produkt',
            'language'       => 'en',
            'translation_of' => '5',
        ]), [5 => $product]);

        self::assertNull($this->savedProduct, 'A product cannot be a translation of itself.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testUpdateRejectsLanguageChangeIntoOriginalLanguage(): void
    {
        $translation = new Product('Produkt', new Slug('produkt'));
        $translation->setId(5);
        $translation->setLanguage('de');
        $translation->setTranslationOf(1);

        $original = new Product('Product', new Slug('product'));
        $original->setId(1);
        $original->setLanguage('en');

        $this->update(5, $this->productBody([
            'name'     => 'Produkt',
            'language' => 'en',
        ]), [5 => $translation, 1 => $original], [1 => [$translation]]);

        self::assertNull($this->savedProduct, 'A translation cannot switch to the original language.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testStoreRejectsNegativePrice(): void
    {
        $this->store($this->productBody(['price' => '-10']));

        self::assertNull($this->savedProduct, 'A negative product price must be rejected.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testStoreRejectsNegativeShippingCost(): void
    {
        $this->store($this->productBody([
            'shipping_class' => 'custom',
            'shipping_cost'  => '-5',
        ]));

        self::assertNull($this->savedProduct, 'A negative shipping cost must be rejected.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testStoreRejectsNegativeShippingTime(): void
    {
        $this->store($this->productBody([
            'shipping_time_min' => '-2',
            'shipping_time_max' => '-1',
        ]));

        self::assertNull($this->savedProduct, 'Negative delivery estimates must be rejected.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testStoreRejectsNonExistentScheduledPublishDate(): void
    {
        $this->store($this->productBody([
            'set_schedule' => '1',
            'published_at' => '2027-02-31T10:00',
        ]));

        self::assertNull($this->savedProduct, 'A calendar day that does not exist must not be normalised into March.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testScheduledStatusRejectsPastExpiryDate(): void
    {
        $this->store($this->productBody([
            'status'       => 'scheduled',
            'published_at' => '2027-01-10T10:00',
            'expires_at'   => '2020-01-01T00:00',
        ]));

        self::assertNull($this->savedProduct, 'An expiry in the past must be refused for scheduled products too.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testStoreRejectsNonExistentSaleStartDate(): void
    {
        $this->store($this->productBody([
            'sale_price'       => '8',
            'sale_price_start' => '2027-02-31T10:00',
        ]));

        self::assertNull($this->savedProduct, 'An invalid sale window date must be refused.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testStoreDropsInvalidVariationSaleDate(): void
    {
        $this->store($this->productBody([
            'variations' => [[
                'attr_name'        => ['Size'],
                'attr_value'       => ['M'],
                'price'            => '20',
                'sale_price_start' => 'not-a-date',
                'stock_quantity'   => '1',
                'stock_status'     => 'in_stock',
            ]],
        ]));

        self::assertInstanceOf(Product::class, $this->savedProduct);
        self::assertIsArray($this->savedVariations);
        self::assertCount(1, $this->savedVariations);
        self::assertNull($this->savedVariations[0]['sale_price_start'], 'An unreadable variation sale date must be dropped.');
    }
}
