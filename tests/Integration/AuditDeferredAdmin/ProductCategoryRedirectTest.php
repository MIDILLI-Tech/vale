<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditDeferredAdmin;

use PHPUnit\Framework\Attributes\CoversNothing;
use ValeApp\Infrastructure\Content\RedirectService;
use ValeApp\Tests\Integration\AuditAdminContent\AdminContentTestCase;

#[CoversNothing]
final class ProductCategoryRedirectTest extends AdminContentTestCase
{
    public function testSlugChangeRedirectsTheRealQueryStringCategoryUrl(): void
    {
        $oldSlug = 'old-cat-' . bin2hex(random_bytes(3));
        $newSlug = 'new-cat-' . bin2hex(random_bytes(3));

        $this->db->insert(VL_DB_PREFIX . 'product_categories', [
            'name'       => 'Old Category',
            'slug'       => $oldSlug,
            'language'   => 'en',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $categoryId = (int) $this->db->lastInsertId();

        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $response = $this->send('PUT', '/admin/product-categories/' . $categoryId, [
            'name'            => 'Old Category',
            'slug'            => $newSlug,
            'language'        => 'en',
            'create_redirect' => '1',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());

        $row = $this->db->fetchAssociative(
            'SELECT old_path, new_path FROM ' . VL_DB_PREFIX . 'redirects WHERE old_path = ?',
            ['/shop?category=' . $oldSlug],
        );
        self::assertIsArray($row, 'The redirect must use the real product-category URL (query string).');
        self::assertSame('/shop?category=' . $newSlug, $row['new_path']);

        $redirects = $this->app->getContainer()->get(RedirectService::class);
        self::assertSame(
            '/shop?category=' . $newSlug,
            $redirects->findRedirectForRequest('/shop', 'category=' . $oldSlug),
        );
    }
}
