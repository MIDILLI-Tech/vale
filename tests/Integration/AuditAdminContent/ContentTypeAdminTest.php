<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminContent;

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class ContentTypeAdminTest extends AdminContentTestCase
{
    public function testToggleActiveRefusesSystemContentType(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);
        $postTypeId = (int) $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . "content_types WHERE slug = 'post'");

        $response = $this->send('POST', '/admin/content-types/' . $postTypeId . '/toggle-active', [], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            1,
            (int) $this->db->fetchOne('SELECT is_active FROM ' . VL_DB_PREFIX . 'content_types WHERE id = ?', [$postTypeId])
        );
    }

    public function testUpdateRejectsEmptyName(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);
        $slug   = 'portfolio-' . bin2hex(random_bytes(3));
        $typeId = $this->insertContentType($slug, 'Portfolio');

        $response = $this->send('PUT', '/admin/content-types/' . $typeId, [
            'name'              => '   ',
            'slug'              => $slug,
            'description'       => '',
            'icon'              => 'document-text',
            'supports'          => ['title'],
            'field_schema_json' => '[]',
            'route_prefix'      => '',
        ], $this->csrfHeaders());

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(
            'Portfolio',
            $this->db->fetchOne('SELECT name FROM ' . VL_DB_PREFIX . 'content_types WHERE id = ?', [$typeId])
        );
    }
}
