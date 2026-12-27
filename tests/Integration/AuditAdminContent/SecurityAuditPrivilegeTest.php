<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminContent;

use PHPUnit\Framework\Attributes\CoversNothing;
use ValeApp\Application\Maintenance\ExportImportService;

#[CoversNothing]
final class SecurityAuditPrivilegeTest extends AdminContentTestCase
{
    private const AUTHOR = ['posts.list', 'posts.create', 'posts.edit'];

    /** @return array<string, mixed> */
    private function postForm(array $fields): array
    {
        return $fields + ['title' => 'Planned', 'slug' => '', 'body' => '<p>x</p>', 'status' => 'draft', 'language' => 'en', 'content_type' => 'post'];
    }

    private function column(string $table, string $column, int $id): mixed
    {
        return $this->db->fetchOne('SELECT ' . $column . ' FROM ' . VL_DB_PREFIX . $table . ' WHERE id = ?', [$id]);
    }

    private function role(string $slug, array $permissions): int
    {
        $this->db->insert(VL_DB_PREFIX . 'roles', ['slug' => $slug, 'name' => $slug, 'is_system' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        $roleId = (int) $this->db->lastInsertId();
        foreach ($permissions as $permission) {
            $this->db->insert(VL_DB_PREFIX . 'role_permissions', [
                'role_id'       => $roleId,
                'permission_id' => $this->permissionId($permission),
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
        }

        return $roleId;
    }

    private function permissionId(string $slug): int
    {
        return (int) $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'permissions WHERE slug = ?', [$slug]);
    }

    public function testSchedulingNeedsThePublishPermission(): void
    {
        $author = $this->createUser();
        $this->login($author, 'author', self::AUTHOR);
        $schedule = ['set_schedule' => '1', 'published_at' => '2026-01-01T10:00'];

        self::assertSame(403, $this->send('POST', '/admin/posts', $this->postForm($schedule), $this->csrfHeaders())->getStatusCode());

        $draft = $this->insertPost('post', 'draft', $author);
        self::assertSame(403, $this->send('PUT', '/admin/posts/' . $draft, $this->postForm($schedule), $this->csrfHeaders())->getStatusCode());
        self::assertSame('draft', $this->column('posts', 'status', $draft));

        $replacement = $this->insertPost('post', 'draft', $author);
        $swap        = $this->postForm(['set_schedule' => '1', 'swap_post_id' => (string) $replacement, 'expires_at' => '2099-01-01T10:00']);
        self::assertSame(403, $this->send('PUT', '/admin/posts/' . $draft, $swap, $this->csrfHeaders())->getStatusCode());

        $this->login($author, 'author', [...self::AUTHOR, 'posts.publish']);
        self::assertSame(302, $this->send('PUT', '/admin/posts/' . $draft, $this->postForm($schedule), $this->csrfHeaders())->getStatusCode());
        self::assertSame('scheduled', $this->column('posts', 'status', $draft));
    }

    public function testAnAuthorMayStillEditAPostSomebodyElseScheduled(): void
    {
        $author = $this->createUser();
        $post   = $this->insertPost('post', 'scheduled', $author, ['published_at' => '2099-05-01 10:00:00']);
        $this->login($author, 'author', self::AUTHOR);

        $same = $this->postForm(['title' => 'Better title', 'set_schedule' => '1', 'published_at' => '2099-05-01T10:00']);
        self::assertSame(302, $this->send('PUT', '/admin/posts/' . $post, $same, $this->csrfHeaders())->getStatusCode());
        self::assertSame('Better title', $this->column('posts', 'title', $post));

        $earlier = $this->postForm(['set_schedule' => '1', 'published_at' => '2026-01-01T10:00']);
        self::assertSame(403, $this->send('PUT', '/admin/posts/' . $post, $earlier, $this->csrfHeaders())->getStatusCode());
    }

    public function testCommentsFollowTheRightsOnTheirEntry(): void
    {
        $author  = $this->createUser();
        $other   = $this->createUser();
        $own     = $this->comment('post', $this->insertPost('post', 'published', $author));
        $foreign = $this->comment('post', $this->insertPost('post', 'published', $other));
        $review  = $this->comment('product', 4711);
        $this->login($author, 'author', [...self::AUTHOR, 'posts.delete']);

        $approve = fn (int $id): int => $this->send('POST', "/admin/comments/{$id}/moderate", ['action' => 'approve'], $this->csrfHeaders())->getStatusCode();
        self::assertSame(302, $approve($own));
        self::assertSame(403, $approve($foreign));
        self::assertSame(403, $approve($review));
        self::assertSame(403, $this->send('GET', "/admin/comments/{$foreign}/edit")->getStatusCode());
        self::assertSame(403, $this->send('DELETE', "/admin/comments/{$foreign}", [], $this->csrfHeaders())->getStatusCode());

        $this->send('POST', '/admin/bulk/comments', ['ids' => json_encode([$foreign, $review]), 'action' => 'delete'], $this->csrfHeaders());
        self::assertSame('approved', $this->column('comments', 'status', $own));
        self::assertSame('pending', $this->column('comments', 'status', $foreign));
        self::assertSame('pending', $this->column('comments', 'status', $review));

        $this->login($author, 'editor', [...self::AUTHOR, 'posts.edit_others']);
        self::assertSame(302, $approve($foreign));
    }

    private function comment(string $type, int $entityId): int
    {
        $this->db->insert(VL_DB_PREFIX . 'comments', [
            'entity_type'  => $type,
            'entity_id'    => $entityId,
            'author_name'  => 'Commenter',
            'author_email' => 'commenter@example.com',
            'body'         => 'Hello',
            'status'       => 'pending',
            'created_at'   => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function testOnlyAdministratorsStoreScripts(): void
    {
        $html   = '<p onclick="steal()">Hi</p><script>steal()</script>';
        $author = $this->createUser();
        $post   = $this->insertPost('post', 'draft', $author);

        $this->login($author, 'author', self::AUTHOR);
        $this->send('PUT', '/admin/posts/' . $post, $this->postForm(['body' => $html]), $this->csrfHeaders());
        self::assertSame('<p>Hi</p>', $this->column('posts', 'body', $post));

        $this->login($author, 'super_admin');
        $this->send('PUT', '/admin/posts/' . $post, $this->postForm(['body' => $html]), $this->csrfHeaders());
        self::assertSame($html, $this->column('posts', 'body', $post));
    }

    public function testLookupsKeepForeignDraftsAndFormSettingsClosed(): void
    {
        $author = $this->createUser();
        $draft  = $this->insertPost('post', 'draft', $this->createUser(), ['body' => '<p>secret</p>']);
        $form   = $this->insertForm('Contact', 'contact-' . bin2hex(random_bytes(3)));
        $this->db->update(VL_DB_PREFIX . 'forms', ['notify_email' => 'boss@example.com'], ['id' => $form]);

        $this->login($author, 'author', self::AUTHOR);
        $post = json_decode((string) $this->send('GET', "/admin/posts/{$draft}/json")->getBody(), true);
        self::assertSame($draft, $post['id']);
        self::assertSame('', $post['body']);
        self::assertStringNotContainsString('boss@example.com', (string) $this->send('GET', "/admin/forms/{$form}/json")->getBody());

        $this->login($author, 'editor', [...self::AUTHOR, 'posts.edit_others', 'forms.manage']);
        self::assertStringContainsString('secret', (string) $this->send('GET', "/admin/posts/{$draft}/json")->getBody());
        self::assertStringContainsString('boss@example.com', (string) $this->send('GET', "/admin/forms/{$form}/json")->getBody());
    }

    public function testAHigherAccountCannotBeLockedOutOrDowngraded(): void
    {
        $roleId = $this->role('chief-' . bin2hex(random_bytes(3)), ['settings.edit']);
        $target = $this->createUser('editor', [], 'Chief');
        $this->db->insert(VL_DB_PREFIX . 'user_roles', ['user_id' => $target, 'role_id' => $roleId, 'created_at' => date('Y-m-d H:i:s')]);
        $email = (string) $this->column('users', 'email', $target);

        $this->login($this->createUser(), 'editor', ['users.list', 'users.edit']);
        $form = ['name' => 'Chief', 'email' => $email, 'locale' => 'en'];
        $this->send('PUT', '/admin/users/' . $target, $form, $this->csrfHeaders());
        self::assertSame(1, (int) $this->column('users', 'is_active', $target));

        $this->send('PUT', '/admin/users/' . $target, $form + ['is_active' => '1', 'role' => 'subscriber'], $this->csrfHeaders());
        self::assertSame($roleId, (int) $this->db->fetchOne('SELECT role_id FROM ' . VL_DB_PREFIX . 'user_roles WHERE user_id = ?', [$target]));
    }

    public function testNobodyTakesAwayPermissionsTheyDoNotHold(): void
    {
        $slug   = 'finance-' . bin2hex(random_bytes(3));
        $roleId = $this->role($slug, ['settings.edit', 'posts.list']);
        $this->login($this->createUser(), 'editor', ['roles.manage', 'users.list', 'posts.list']);
        $count = fn (): int => (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'role_permissions WHERE role_id = ?', [$roleId]);

        $this->send('PUT', '/admin/roles/' . $roleId, ['name' => $slug, 'permission_ids' => [$this->permissionId('posts.list')]], $this->csrfHeaders());
        self::assertSame(2, $count());

        $this->send('DELETE', '/admin/roles/' . $roleId, [], $this->csrfHeaders());
        self::assertSame(2, $count());

        $keep = ['name' => $slug, 'permission_ids' => [$this->permissionId('settings.edit')]];
        $this->send('PUT', '/admin/roles/' . $roleId, $keep, $this->csrfHeaders());
        self::assertSame(1, $count(), 'A permission the acting user holds can be removed.');
    }

    public function testAnImportHandsOutOnlyAssignableRoles(): void
    {
        $import = $this->app->getContainer()->get(ExportImportService::class);
        $user   = static fn (string $email): array => ['version' => '1.0.0', 'data' => ['users' => [
            ['id' => 900, 'email' => $email, 'password' => 'x', 'name' => 'Imported', 'role_slugs' => ['super_admin']],
        ]]];
        $roles = fn (string $email): array => $this->db->fetchFirstColumn(
            'SELECT r.slug FROM ' . VL_DB_PREFIX . 'roles r INNER JOIN ' . VL_DB_PREFIX . 'user_roles ur ON ur.role_id = r.id'
            . ' INNER JOIN ' . VL_DB_PREFIX . 'users u ON u.id = ur.user_id WHERE u.email = ?',
            [$email],
        );

        $result = $import->import($user('limited@example.com'), false, ['assignable_roles' => ['subscriber', 'editor']]);
        self::assertTrue($result['success'], json_encode($result));
        self::assertSame(['subscriber'], $roles('limited@example.com'));
        self::assertStringContainsString('super_admin', implode(' ', $result['warnings']));

        $import->import($user('full@example.com'));
        self::assertSame(['super_admin'], $roles('full@example.com'));
    }
}
