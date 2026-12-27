<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Menu;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Menu\SaveMenuUseCase;
use ValeApp\Domain\Menu\Entity\Menu;
use ValeApp\Domain\Shared\Exception\ValidationException;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Content\SlugService;
use ValeApp\Tests\Unit\AuditAppServices\Support\InMemoryMenuRepository;

final class SaveMenuUseCaseAuditTest extends TestCase
{
    /** @param callable(string, array): Slug|null $unique */
    private function useCase(InMemoryMenuRepository $repository, ?callable $unique = null): SaveMenuUseCase
    {
        $slugs = $this->createStub(SlugService::class);
        $slugs->method('unique')->willReturnCallback(
            $unique ?? static fn (string $text): Slug => Slug::fromString($text),
        );

        return new SaveMenuUseCase($repository, $slugs);
    }

    private function existingMenu(int $id, string $name, string $language, ?int $translationOf = null, ?string $slug = null): Menu
    {
        $menu = new Menu($name, new Slug($slug ?? strtolower($name)));
        $menu->setId($id);
        $menu->setLanguage($language);
        $menu->setTranslationOf($translationOf);

        return $menu;
    }

    public function testTranslationIntoTheOriginalLanguageIsRejected(): void
    {
        $repository = new InMemoryMenuRepository();
        $repository->save($this->existingMenu(10, 'Main', 'en'));

        $this->expectException(ValidationException::class);

        $this->useCase($repository)->execute([
            'name'           => 'Main EN',
            'language'       => 'en',
            'translation_of' => '10',
        ]);
    }

    public function testTranslationOfATranslationIsRejected(): void
    {
        $repository = new InMemoryMenuRepository();
        $repository->save($this->existingMenu(10, 'Main', 'en'));
        $repository->save($this->existingMenu(11, 'Ana', 'tr', 10));

        $this->expectException(ValidationException::class);

        $this->useCase($repository)->execute([
            'name'           => 'Haupt',
            'language'       => 'de',
            'translation_of' => '11',
        ]);
    }

    public function testMenuCannotTranslateItselfOnUpdate(): void
    {
        $repository = new InMemoryMenuRepository();
        $repository->save($this->existingMenu(5, 'Main', 'en'));

        $this->expectException(ValidationException::class);

        $this->useCase($repository)->execute([
            'name'           => 'Main',
            'translation_of' => '5',
        ], [], 5);
    }

    public function testSlugUniquenessUsesTheLanguageBeingSaved(): void
    {
        $repository = new InMemoryMenuRepository();
        $repository->save($this->existingMenu(1, 'Old', 'en', null, 'old'));
        $repository->save($this->existingMenu(2, 'Shared', 'tr', null, 'shared'));

        $seenParams = [];
        $useCase    = $this->useCase(
            $repository,
            static function (string $text, string $table, string $column = 'slug', ?int $excludeId = null, ?string $extraWhere = null, array $extraParams = []) use (&$seenParams): Slug {
                $seenParams[] = $extraParams;
                return new Slug(($extraParams[0] ?? '') === 'tr' ? $text . '-1' : $text);
            },
        );

        $saved = $useCase->execute([
            'name'     => 'Shared',
            'slug'     => 'shared',
            'language' => 'tr',
            'location' => '',
        ], [], 1);

        self::assertSame('tr', $saved->getLanguage());
        self::assertSame('shared-1', (string) $saved->getSlug());
        self::assertSame(['tr'], $seenParams[0]);
    }

    public function testLocationIsKeptWhenTheUpdateOmitsIt(): void
    {
        $repository = new InMemoryMenuRepository();
        $menu       = $this->existingMenu(5, 'Main', 'en');
        $menu->setLocation('footer');
        $repository->save($menu);

        $saved = $this->useCase($repository)->execute(['name' => 'Renamed'], [], 5);

        self::assertSame('footer', $saved->getLocation());
    }

    public function testItemCannotBeItsOwnParent(): void
    {
        $repository = new InMemoryMenuRepository();

        $saved = $this->useCase($repository)->execute(
            ['name' => 'Main', 'language' => 'en'],
            [['label' => 'Child', 'parent_index' => 0]],
        );

        $items = $repository->findItemsByMenuId((int) $saved->getId());
        self::assertCount(1, $items);
        self::assertNull($items[0]->getParentId());
    }

    public function testParentCycleIsBroken(): void
    {
        $repository = new InMemoryMenuRepository();

        $saved = $this->useCase($repository)->execute(
            ['name' => 'Main', 'language' => 'en'],
            [
                ['label' => 'A', 'parent_index' => 1],
                ['label' => 'B', 'parent_index' => 0],
            ],
        );

        $items = $repository->findItemsByMenuId((int) $saved->getId());
        self::assertCount(2, $items);
        self::assertNull($items[0]->getParentId(), 'A must not point at B while B points at A.');
        self::assertSame($items[0]->getId(), $items[1]->getParentId());
    }
}
