<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Content;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Content\SaveCategoryUseCase;
use ValeApp\Domain\Content\Entity\Category;
use ValeApp\Domain\Content\Repository\CategoryRepositoryInterface;
use ValeApp\Domain\Shared\Exception\ValidationException;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Content\RedirectService;
use ValeApp\Infrastructure\Content\SlugService;

final class SaveCategoryUseCaseAuditTest extends TestCase
{
    /** @param array<int, Category> $categories */
    private function useCase(array $categories, ?Category &$saved = null): SaveCategoryUseCase
    {
        $repository = $this->createStub(CategoryRepositoryInterface::class);
        $repository->method('findById')->willReturnCallback(
            static fn (int $id): ?Category => $categories[$id] ?? null,
        );
        $repository->method('findTranslations')->willReturn([]);
        $repository->method('save')->willReturnCallback(
            static function (Category $category) use (&$saved): Category {
                $saved = $category;
                if ($category->getId() === null) {
                    $category->setId(50);
                }
                return $category;
            },
        );

        $slugs = $this->createStub(SlugService::class);
        $slugs->method('unique')->willReturn(new Slug('category'));

        return new SaveCategoryUseCase($repository, $slugs, $this->createStub(RedirectService::class));
    }

    public function testTranslationOfAnotherContentTypeIsRejected(): void
    {
        $original = new Category('Product Cat', new Slug('product-cat'), 'product');
        $original->setId(10);
        $original->setLanguage('en');

        $useCase = $this->useCase([10 => $original]);

        $this->expectException(ValidationException::class);

        $useCase->execute([
            'name'           => 'Post Cat',
            'content_type'   => 'post',
            'language'       => 'tr',
            'translation_of' => '10',
        ]);
    }

    public function testParentFromAnotherContentTypeIsRejected(): void
    {
        $parent = new Category('Product Parent', new Slug('product-parent'), 'product');
        $parent->setId(11);
        $parent->setLanguage('en');

        $useCase = $this->useCase([11 => $parent]);

        $this->expectException(ValidationException::class);

        $useCase->execute([
            'name'         => 'Post Child',
            'content_type' => 'post',
            'language'     => 'en',
            'parent_id'    => '11',
        ]);
    }

    public function testCategoryCannotBecomeItsOwnParent(): void
    {
        $category = new Category('Category', new Slug('category'), 'post');
        $category->setId(5);
        $category->setLanguage('en');

        $useCase = $this->useCase([5 => $category]);

        $this->expectException(ValidationException::class);

        $useCase->execute([
            'name'         => 'Category',
            'content_type' => 'post',
            'parent_id'    => '5',
        ], 5);
    }

    public function testCategoryCannotCreateAParentCycle(): void
    {
        $root = new Category('Root', new Slug('root'), 'post');
        $root->setId(5);
        $root->setLanguage('en');

        $child = new Category('Child', new Slug('child'), 'post');
        $child->setId(6);
        $child->setParentId(5);
        $child->setLanguage('en');

        $useCase = $this->useCase([5 => $root, 6 => $child]);

        $this->expectException(ValidationException::class);

        $useCase->execute([
            'name'         => 'Root',
            'content_type' => 'post',
            'parent_id'    => '6',
        ], 5);
    }
}
