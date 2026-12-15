<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Content;

use DomainException;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

/**
 * Detects collisions between manual content aliases and real content URLs.
 *
 * A manual alias is "shadowed" when content now lives at the alias URL: the
 * front controller serves that content directly, so the alias redirect never
 * fires. The alias row is kept (editorial intent), but both screens must tell
 * the editor about the overlap.
 */
final class AliasConflictResolver
{
    public function __construct(
        private readonly RedirectService $redirects,
        private readonly PostRepositoryInterface $posts,
        private readonly ProductRepositoryInterface $products,
        private readonly ContentTypeRepositoryInterface $contentTypes,
        private readonly DbalSettingsRepository $settings,
    ) {
    }

    /**
     * Aliases of the content at $canonical whose URL is now served by another
     * entry. Keyed by alias leaf for the edit-screen alias chips.
     *
     * @return list<array{leaf: string, kind: string, title: string, edit_path: string, type_name?: string}>
     */
    public function chipConflicts(string $canonical, string $basePath): array
    {
        $conflicts = [];
        foreach ($this->redirects->aliasLeafPaths($canonical, $basePath) as $alias) {
            $occupant = $this->findOccupant($alias['old_path']);
            if ($occupant !== null) {
                $conflicts[] = ['leaf' => $alias['leaf']] + $occupant;
            }
        }

        return $conflicts;
    }

    /**
     * Manual aliases shadowed by the content saved at $canonical.
     *
     * @return list<array{leaf: string, kind: string, title: string, edit_path: string, type_name?: string}>
     */
    public function shadowedBySaved(string $canonical): array
    {
        $canonical = '/' . ltrim($canonical, '/');
        $leaf      = str_contains($canonical, '/')
            ? substr($canonical, (int) strrpos($canonical, '/') + 1)
            : ltrim($canonical, '/');

        $items = [];
        foreach ($this->redirects->findShadowedManualAliases($canonical) as $ownerPath) {
            $occupant = $this->findOccupant($ownerPath);
            if ($occupant !== null) {
                $items[] = ['leaf' => $leaf] + $occupant;
            }
        }

        return $items;
    }

    /**
     * Resolve a canonical public path to the content entity that serves it.
     *
     * @return array{kind: string, title: string, edit_path: string, type_name?: string}|null
     */
    private function findOccupant(string $path): ?array
    {
        $path = '/' . ltrim($path, '/');
        if ($path === '/') {
            return null;
        }

        $shopBase = '/' . ltrim((string) $this->settings->get('routing_shop_prefix', '/shop'), '/');
        $slugText = $this->singleSegment($this->stripBase($path, $shopBase));
        if ($slugText !== null && ($slug = $this->makeSlug($slugText)) !== null) {
            $product = $this->products->findBySlug($slug);
            if ($product !== null) {
                return [
                    'kind'      => 'product',
                    'title'     => $product->getName(),
                    'edit_path' => '/products/' . $product->getId() . '/edit',
                ];
            }
        }

        $blogBase = '/' . ltrim((string) $this->settings->get('routing_blog_prefix', '/blog'), '/');
        $slugText = $this->singleSegment($this->stripBase($path, $blogBase));
        if ($slugText !== null && ($slug = $this->makeSlug($slugText)) !== null) {
            $post = $this->posts->findBySlug($slug, 'post');
            if ($post !== null) {
                return [
                    'kind'      => 'post',
                    'title'     => $post->getTitle(),
                    'edit_path' => '/posts/' . $post->getId() . '/edit',
                ];
            }
        }

        foreach ($this->contentTypes->findActiveCustom() as $type) {
            $slugText = $this->singleSegment($this->stripBase($path, $type->getPublicBasePath()));
            if ($slugText === null || ($slug = $this->makeSlug($slugText)) === null) {
                continue;
            }
            $entry = $this->posts->findBySlug($slug, (string) $type->getSlug());
            if ($entry !== null) {
                return [
                    'kind'      => 'content_type',
                    'title'     => $entry->getTitle(),
                    'edit_path' => '/posts/' . $entry->getId() . '/edit',
                    'type_name' => $type->getName(),
                ];
            }
        }

        $pagePrefix = $this->settings->get('routing_page_prefix', '');
        $pageBase   = $pagePrefix ? ('/' . ltrim((string) $pagePrefix, '/')) : '';
        $relative   = $this->stripBase($path, $pageBase);
        if ($relative !== null && $relative !== '') {
            $page = $this->posts->findPageByPath($relative);
            if ($page !== null) {
                return [
                    'kind'      => 'page',
                    'title'     => $page->getTitle(),
                    'edit_path' => '/pages/' . $page->getId() . '/edit',
                ];
            }
        }

        return null;
    }

    private function stripBase(string $path, string $base): ?string
    {
        $base = '/' . trim($base, '/');
        if ($base === '/') {
            return ltrim($path, '/');
        }
        if ($path === $base) {
            return '';
        }
        if (str_starts_with($path, $base . '/')) {
            return substr($path, strlen($base) + 1);
        }

        return null;
    }

    private function singleSegment(?string $relative): ?string
    {
        if ($relative === null || $relative === '' || str_contains($relative, '/')) {
            return null;
        }

        return $relative;
    }

    private function makeSlug(string $value): ?Slug
    {
        try {
            return new Slug($value);
        } catch (DomainException) {
            return null;
        }
    }
}
