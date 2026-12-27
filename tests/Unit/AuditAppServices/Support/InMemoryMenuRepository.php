<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Support;

use ValeApp\Domain\Menu\Entity\Menu;
use ValeApp\Domain\Menu\Entity\MenuItem;
use ValeApp\Domain\Menu\Repository\MenuRepositoryInterface;

final class InMemoryMenuRepository implements MenuRepositoryInterface
{
    /** @var array<int, Menu> */
    public array $menus = [];

    /** @var array<int, MenuItem> */
    public array $items = [];

    private int $nextMenuId = 1;
    private int $nextItemId = 100;

    public function findById(int $id): ?Menu
    {
        return $this->menus[$id] ?? null;
    }

    /** @return Menu[] */
    public function findAll(): array
    {
        return array_values($this->menus);
    }

    public function findByLocation(string $location): ?Menu
    {
        foreach ($this->menus as $menu) {
            if ($menu->getLocation() === $location) {
                return $menu;
            }
        }

        return null;
    }

    /** @return Menu[] */
    public function findAllByLocation(string $location): array
    {
        return array_values(array_filter(
            $this->menus,
            static fn (Menu $menu): bool => $menu->getLocation() === $location,
        ));
    }

    public function save(Menu $menu): int
    {
        if ($menu->getId() === null) {
            $menu->setId($this->nextMenuId++);
        }
        $this->menus[(int) $menu->getId()] = $menu;

        return (int) $menu->getId();
    }

    public function delete(int $id): void
    {
        unset($this->menus[$id]);
    }

    public function slugExists(string $slug, ?int $excludeId = null): bool
    {
        return false;
    }

    /** @return MenuItem[] */
    public function findItemsByMenuId(int $menuId): array
    {
        return array_values(array_filter(
            $this->items,
            static fn (MenuItem $item): bool => $item->getMenuId() === $menuId,
        ));
    }

    public function saveItem(MenuItem $item): int
    {
        if ($item->getId() === null) {
            $item->setId($this->nextItemId++);
        }
        $this->items[(int) $item->getId()] = $item;

        return (int) $item->getId();
    }

    public function deleteItem(int $itemId): void
    {
        unset($this->items[$itemId]);
    }

    public function deleteItemsByMenuId(int $menuId): void
    {
        $this->items = array_filter(
            $this->items,
            static fn (MenuItem $item): bool => $item->getMenuId() !== $menuId,
        );
    }

    /** @param MenuItem[] $items */
    public function replaceItems(int $menuId, array $items): void
    {
        $this->deleteItemsByMenuId($menuId);
        foreach ($items as $item) {
            $this->saveItem($item);
        }
    }
}
