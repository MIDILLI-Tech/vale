<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Content;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Content\SaveTagUseCase;
use ValeApp\Domain\Content\Entity\Tag;
use ValeApp\Domain\Content\Repository\TagRepositoryInterface;
use ValeApp\Domain\Shared\Exception\ValidationException;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Content\RedirectService;
use ValeApp\Infrastructure\Content\SlugService;

final class SaveTagUseCaseAuditTest extends TestCase
{
    public function testTranslationOfAnotherContentTypeIsRejected(): void
    {
        $original = new Tag('Product Tag', new Slug('product-tag'), 'product');
        $original->setId(10);
        $original->setLanguage('en');

        $repository = $this->createStub(TagRepositoryInterface::class);
        $repository->method('findById')->willReturnCallback(
            static fn (int $id): ?Tag => $id === 10 ? $original : null,
        );
        $repository->method('findTranslations')->willReturn([]);

        $slugs = $this->createStub(SlugService::class);
        $slugs->method('unique')->willReturn(new Slug('post-tag'));

        $useCase = new SaveTagUseCase($repository, $slugs, $this->createStub(RedirectService::class));

        $this->expectException(ValidationException::class);

        $useCase->execute([
            'name'           => 'Post Tag',
            'content_type'   => 'post',
            'language'       => 'tr',
            'translation_of' => '10',
        ]);
    }
}
