<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminContent;

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class UserPrivilegeBoundaryTest extends AdminContentTestCase
{
    /** @return array{roleId: int, userId: int} */
    private function createHighPrivilegedTarget(): array
    {
        $slug = 'high-role-' . bin2hex(random_bytes(3));
        $this->db->insert(VL_DB_PREFIX . 'roles', [
            'slug'        => $slug,
            'name'        => 'High Role',
            'description' => 'Has settings access',
            'is_system'   => 0,
            'created_at'  => date('Y-m-d H:i:s'),
        ]);
        $roleId = (int) $this->db->lastInsertId();

        $permId = (int) $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . "permissions WHERE slug = 'settings.edit'");
        $this->db->insert(VL_DB_PREFIX . 'role_permissions', [
            'role_id'       => $roleId,
            'permission_id' => $permId,
            'created_at'    => date('Y-m-d H:i:s'),
        ]);

        $userId = $this->createUser('editor', [], 'Protected Target');
        $this->db->insert(VL_DB_PREFIX . 'user_roles', [
            'user_id'    => $userId,
            'role_id'    => $roleId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return ['roleId' => $roleId, 'userId' => $userId];
    }

    public function testAnonymizeRejectsHigherPrivilegedCustomRole(): void
    {
        $target = $this->createHighPrivilegedTarget();
        $actor  = $this->createUser('editor', [], 'Actor');
        $this->login($actor, 'editor', ['users.list', 'users.delete']);

        $response = $this->send('POST', '/admin/users/' . $target['userId'] . '/anonymize', [], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        $row = $this->db->fetchAssociative(
            'SELECT name, is_active FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
            [$target['userId']]
        );
        self::assertSame('Protected Target', $row['name']);
        self::assertSame(1, (int) $row['is_active']);
    }

    public function testDestroyRejectsHigherPrivilegedCustomRole(): void
    {
        $target = $this->createHighPrivilegedTarget();
        $actor  = $this->createUser('editor', [], 'Actor');
        $this->login($actor, 'editor', ['users.list', 'users.delete']);

        $response = $this->send('DELETE', '/admin/users/' . $target['userId'], null, $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertNotFalse($this->db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
            [$target['userId']]
        ));
    }

    public function testBulkActionSkipsHigherPrivilegedCustomRole(): void
    {
        $target = $this->createHighPrivilegedTarget();
        $actor  = $this->createUser('editor', [], 'Actor');
        $this->login($actor, 'editor', ['users.list', 'users.edit']);

        $response = $this->send('POST', '/admin/bulk/users', [
            'ids'    => json_encode([$target['userId']]),
            'action' => 'deactivate',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            1,
            (int) $this->db->fetchOne('SELECT is_active FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$target['userId']])
        );
    }
}
