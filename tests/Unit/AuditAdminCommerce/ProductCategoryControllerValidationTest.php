<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAdminCommerce;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\ProductCategoryController;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\ProductCategory;
use ValeApp\Domain\Shop\Repository\ProductCategoryRepositoryInterface;
use ValeApp\Infrastructure\Content\RedirectService;
use ValeApp\Infrastructure\Content\SlugService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class ProductCategoryControllerValidationTest extends TestCase
{
    private ?ProductCategory $savedCategory = null;
    /** @var int[] */
    private array $deleted = [];
    /** @var array<string, mixed> */
    private array $flashes = [];

    /**
     * @param array<int, ProductCategory> $byId
     * @param ProductCategory[] $all
     * @param array<int, ProductCategory[]> $translations
     */
    private function controller(array $byId = [], array $all = [], array $translations = []): ProductCategoryController
    {
        $this->savedCategory = null;
        $this->deleted       = [];
        $this->flashes       = [];

        $categories = $this->createStub(ProductCategoryRepositoryInterface::class);
        $categories->method('findById')->willReturnCallback(
            static fn (int $id): ?ProductCategory => $byId[$id] ?? null,
        );
        $categories->method('findAll')->willReturnCallback(static fn (): array => $all);
        $categories->method('findTranslations')->willReturnCallback(
            static fn (int $id): array => $translations[$id] ?? [],
        );
        $categories->method('save')->willReturnCallback(function (ProductCategory $category): ProductCategory {
            $this->savedCategory = $category;

            return $category;
        });
        $categories->method('delete')->willReturnCallback(function (int $id): void {
            $this->deleted[] = $id;
        });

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

        $slugService = $this->createStub(SlugService::class);
        $slugService->method('unique')->willReturn(new Slug('category-slug'));
        $slugService->method('generate')->willReturn(new Slug('category-slug'));

        return new ProductCategoryController(
            translator: $translator,
            twig: $this->createStub(Twig::class),
            categories: $categories,
            slugService: $slugService,
            session: $session,
            settings: $settings,
            redirects: $this->createStub(RedirectService::class),
        );
    }

    private function category(int $id, string $language = 'en', ?int $parentId = null, ?int $translationOf = null): ProductCategory
    {
        $category = new ProductCategory('Category ' . $id, new Slug('category-' . $id));
        $category->setId($id);
        $category->setLanguage($language);
        $category->setParentId($parentId);
        $category->setTranslationOf($translationOf);

        return $category;
    }

    /** @return array<string, mixed> */
    private function body(array $extra = []): array
    {
        return array_merge([
            'name'     => 'Category',
            'language' => 'en',
        ], $extra);
    }

    public function testUpdateRejectsSelfTranslation(): void
    {
        $category = $this->category(5, 'de');

        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/admin/product-categories/5')
            ->withParsedBody($this->body(['language' => 'en', 'translation_of' => '5']));
        $this->controller([5 => $category])->update($request, (new ResponseFactory())->createResponse(), ['id' => '5']);

        self::assertNull($this->savedCategory, 'A category cannot be a translation of itself.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testUpdateRejectsLanguageChangeIntoOriginalLanguage(): void
    {
        $translation = $this->category(2, 'de', null, 1);
        $original    = $this->category(1, 'en');

        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/admin/product-categories/2')
            ->withParsedBody($this->body(['language' => 'en']));
        $this->controller([2 => $translation, 1 => $original], [], [1 => [$translation]])
            ->update($request, (new ResponseFactory())->createResponse(), ['id' => '2']);

        self::assertNull($this->savedCategory, 'A translation cannot switch to the original language.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testUpdateRejectsUnknownParentCategory(): void
    {
        $category = $this->category(10, 'en');

        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/admin/product-categories/10')
            ->withParsedBody($this->body(['parent_id' => '999']));
        $this->controller([10 => $category])->update($request, (new ResponseFactory())->createResponse(), ['id' => '10']);

        self::assertNull($this->savedCategory, 'A parent category that does not exist must be rejected.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testStoreRejectsUnknownParentCategory(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/product-categories')
            ->withParsedBody($this->body(['name' => 'Child', 'parent_id' => '999']));
        $this->controller()->store($request, (new ResponseFactory())->createResponse());

        self::assertNull($this->savedCategory, 'Creating a category under a missing parent must be rejected.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testDeletingParentCategoryReparentsItsChildren(): void
    {
        $parent = $this->category(1, 'en');
        $child  = $this->category(2, 'en', 1);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/product-categories/1/delete');
        $this->controller([1 => $parent], [$parent, $child])
            ->destroy($request, (new ResponseFactory())->createResponse(), ['id' => '1']);

        self::assertSame([1], $this->deleted);
        self::assertInstanceOf(ProductCategory::class, $this->savedCategory, 'Child categories must be re-parented before deletion.');
        self::assertNull($child->getParentId());
    }
}
