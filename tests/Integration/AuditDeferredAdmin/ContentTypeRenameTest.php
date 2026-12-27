<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditDeferredAdmin;

use PHPUnit\Framework\Attributes\CoversNothing;
use ValeApp\Tests\Integration\AuditAdminContent\AdminContentTestCase;

#[CoversNothing]
final class ContentTypeRenameTest extends AdminContentTestCase
{
    public function testRenamingAContentTypeSlugMovesCategoriesAndTags(): void
    {
        $suffix  = bin2hex(random_bytes(3));
        $oldSlug = 'portfolio-' . $suffix;
        $newSlug = 'projects-' . $suffix;

        $typeId = $this->insertContentType($oldSlug, 'Portfolio');

        $this->db->insert(VL_DB_PREFIX . 'categories', [
            'content_type' => $oldSlug,
            'language'     => 'en',
            'name'         => 'Portfolio Category',
            'slug'         => 'portfolio-cat-' . $suffix,
            'created_at'   => date('Y-m-d H:i:s'),
        ]);
        $categoryId = (int) $this->db->lastInsertId();

        $this->db->insert(VL_DB_PREFIX . 'tags', [
            'content_type' => $oldSlug,
            'language'     => 'en',
            'name'         => 'Portfolio Tag',
            'slug'         => 'portfolio-tag-' . $suffix,
            'created_at'   => date('Y-m-d H:i:s'),
        ]);
        $tagId = (int) $this->db->lastInsertId();

        $actor  = $this->createUser('super_admin');
        $postId = $this->insertPost($oldSlug, 'draft', $actor);
        $this->login($actor, 'super_admin', []);

        $response = $this->send('PUT', '/admin/content-types/' . $typeId, [
            'name'              => 'Projects',
            'slug'              => $newSlug,
            'description'       => '',
            'icon'              => 'document-text',
            'supports'          => ['title', 'editor', 'categories', 'tags'],
            'field_schema_json' => '[]',
            'route_prefix'      => '',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());

        self::assertSame(
            $newSlug,
            $this->db->fetchOne('SELECT slug FROM ' . VL_DB_PREFIX . 'content_types WHERE id = ?', [$typeId]),
        );
        self::assertSame(
            $newSlug,
            $this->db->fetchOne('SELECT content_type FROM ' . VL_DB_PREFIX . 'categories WHERE id = ?', [$categoryId]),
            'Categories of the renamed content type must move to the new slug.',
        );
        self::assertSame(
            $newSlug,
            $this->db->fetchOne('SELECT content_type FROM ' . VL_DB_PREFIX . 'tags WHERE id = ?', [$tagId]),
            'Tags of the renamed content type must move to the new slug.',
        );
        self::assertSame(
            $newSlug,
            $this->db->fetchOne('SELECT content_type FROM ' . VL_DB_PREFIX . 'posts WHERE id = ?', [$postId]),
        );
    }
}
