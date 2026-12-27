<?php

declare(strict_types=1);

namespace ValeApp\Application\Menu;

use ValeApp\Domain\Menu\Entity\Menu;
use ValeApp\Domain\Menu\Entity\MenuItem;
use ValeApp\Domain\Menu\Repository\MenuRepositoryInterface;
use ValeApp\Domain\Shared\Exception\ValidationException;
use ValeApp\Infrastructure\Content\SlugService;

final class SaveMenuUseCase
{
    public function __construct(
        private readonly MenuRepositoryInterface $menus,
        private readonly SlugService $slugs,
    ) {
    }

    /**
     * @param array{name: string, slug?: string, location?: string} $data
     * @param array<int, array{label: string, type?: string, url?: string, target?: string, reference_id?: int|null, parent_id?: int|null, sort_order?: int, css_class?: string}> $items
     */
    public function execute(array $data, array $items = [], ?int $id = null): Menu
    {
        if (empty($data['name'])) {
            throw ValidationException::withMessages(['name' => 'Menu name is required.']);
        }

        if ($id !== null) {
            $menu = $this->menus->findById($id);
            if ($menu === null) {
                throw ValidationException::withMessages(['id' => 'Menu not found.']);
            }
            $menu->setName($data['name']);

            $language = isset($data['language']) && $data['language'] !== ''
                ? (string) $data['language']
                : $menu->getLanguage();
            $translationOf = array_key_exists('translation_of', $data)
                ? ($data['translation_of'] !== '' && $data['translation_of'] !== null ? (int) $data['translation_of'] : null)
                : $menu->getTranslationOf();

            $this->validateTranslation($translationOf, $language, $id);

            $slug = $this->slugs->unique(
                $data['slug'] ?? $data['name'],
                VL_DB_PREFIX . 'menus',
                'slug',
                $id,
                'language = ?',
                [$language]
            );
            $menu->setSlug($slug);
            $menu->setLanguage($language);
            $menu->setTranslationOf($translationOf);
        } else {
            $lang          = $data['language'] ?? 'en';
            $translationOf = isset($data['translation_of']) && $data['translation_of'] !== '' ? (int) $data['translation_of'] : null;

            $this->validateTranslation($translationOf, (string) $lang, null);

            $slug = $this->slugs->unique(
                $data['slug'] ?? $data['name'],
                VL_DB_PREFIX . 'menus',
                'slug',
                null,
                'language = ?',
                [$lang]
            );
            $menu = new Menu($data['name'], $slug);
            $menu->setLanguage((string) $lang);
            $menu->setTranslationOf($translationOf);
        }

        if (array_key_exists('location', $data)) {
            $location = $data['location'];
            $menu->setLocation($location !== null && $location !== '' ? (string) $location : null);
        }
        $this->menus->save($menu);

        if ($items === [] && $id !== null) {
            // Every item was removed in the editor.
            $this->menus->replaceItems($id, []);
        }

        // Replace menu items
        if (!empty($items)) {
            $items          = array_values($items);
            $menuItems      = [];
            $parentIndexMap = []; // itemIndex => parent_index
            foreach ($items as $i => $itemData) {
                $mi = new MenuItem($menu->getId(), $itemData['label']);
                $mi->setType($itemData['type'] ?? 'custom');
                $mi->setUrl($itemData['url'] ?? null);
                $mi->setTarget($itemData['target'] ?? '_self');
                $mi->setReferenceId(isset($itemData['reference_id']) && $itemData['reference_id'] !== '' ? (int) $itemData['reference_id'] : null);
                $mi->setSortOrder($itemData['sort_order'] ?? $i);
                $mi->setCssClass($itemData['css_class'] ?? null);
                // parent_index will be resolved to parent_id after all items are saved
                $parentIndexMap[$i] = isset($itemData['parent_index']) ? (int) $itemData['parent_index'] : -1;
                $menuItems[]        = $mi;
            }
            $this->menus->replaceItems($menu->getId(), $menuItems);

            // Second pass: resolve parent_index -> parent_id (now all items have DB IDs)
            $needsUpdate       = false;
            $resolvedParentIdx = [];
            foreach ($menuItems as $i => $mi) {
                $resolvedParentIdx[$i] = null;
                $pIdx                  = $parentIndexMap[$i] ?? -1;
                if ($pIdx < 0 || $pIdx === $i || !isset($menuItems[$pIdx])) {
                    continue;
                }

                $walk  = $pIdx;
                $seen  = [];
                $valid = true;
                while ($walk !== null && $walk >= 0) {
                    if ($walk === $i || isset($seen[$walk])) {
                        $valid = false;
                        break;
                    }
                    $seen[$walk] = true;
                    if (array_key_exists($walk, $resolvedParentIdx)) {
                        $walk = $resolvedParentIdx[$walk];
                    } else {
                        $next = $parentIndexMap[$walk] ?? -1;
                        $walk = $next >= 0 ? $next : null;
                    }
                }

                if (!$valid) {
                    continue;
                }

                $resolvedParentIdx[$i] = $pIdx;
                $mi->setParentId($menuItems[$pIdx]->getId());
                $needsUpdate = true;
            }
            if ($needsUpdate) {
                foreach ($menuItems as $mi) {
                    if ($mi->getParentId() !== null) {
                        $this->menus->saveItem($mi);
                    }
                }
            }
        }

        return $menu;
    }

    private function validateTranslation(?int $translationOf, string $language, ?int $selfId): void
    {
        if ($translationOf === null) {
            return;
        }

        if ($selfId !== null && $translationOf === $selfId) {
            throw ValidationException::withMessages(['translation_of' => 'A menu cannot be a translation of itself.']);
        }

        $original = $this->menus->findById($translationOf);
        if ($original === null) {
            throw ValidationException::withMessages(['translation_of' => 'Selected original not found.']);
        }

        if ($original->getTranslationOf() !== null) {
            throw ValidationException::withMessages(['translation_of' => 'Cannot translate a translation.']);
        }

        if ($original->getLanguage() === $language) {
            throw ValidationException::withMessages(['translation_of' => 'Cannot translate into the same language.']);
        }

        foreach ($this->menus->findAll() as $menu) {
            if ($menu->getId() === $selfId) {
                continue;
            }
            if ($menu->getTranslationOf() === $translationOf && $menu->getLanguage() === $language) {
                throw ValidationException::withMessages(['translation_of' => 'This original already has a translation in this language.']);
            }
        }
    }
}
