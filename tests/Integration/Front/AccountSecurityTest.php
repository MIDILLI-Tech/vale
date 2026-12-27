<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Front;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;

/**
 * Runs the account and user-management guards through the real routes,
 * middleware and database.
 */
#[CoversNothing]
final class AccountSecurityTest extends TestCase
{
    private App $app;
    private Connection $db;
    private static string $testDbPath;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_acc_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['APP_KEY']   = bin2hex(random_bytes(32));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$testDbPath;

        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$testDbPath);

        $wrapper = new \Phinx\Wrapper\TextWrapper(new \Phinx\Console\PhinxApplication(), [
            'configuration' => dirname(__DIR__, 3) . '/phinx.php',
            'environment'   => 'default',
        ]);
        $wrapper->getMigrate();
        $wrapper->getSeed();
    }

    public static function tearDownAfterClass(): void
    {
        gc_collect_cycles();
        @unlink(self::$testDbPath);
        @unlink(self::$testDbPath . '-wal');
        @unlink(self::$testDbPath . '-shm');
    }

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;
        $this->db  = $app->getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testFirstSessionVersionBumpEndsRunningSessions(): void
    {
        $id = $this->createUser('version@example.com', 'subscriber');
        $this->login($id, 'subscriber');
        self::assertSame(200, $this->send('GET', '/account/profile')->getStatusCode());

        $this->db->executeStatement('UPDATE ' . VL_DB_PREFIX . 'users SET session_version = 1 WHERE id = ?', [$id]);
        $response = $this->send('GET', '/account/profile');

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/login', $response->getHeaderLine('Location'));
    }

    public function testBulkDeleteNeedsMoreThanTheListPermission(): void
    {
        $actor  = $this->createUser('lister@example.com', 'editor');
        $target = $this->createUser('target@example.com', 'subscriber');
        $body   = ['ids' => (string) json_encode([$target]), 'action' => 'delete'];

        $this->login($actor, 'editor', ['users.list']);
        $this->send('POST', '/admin/bulk/users', $body);
        self::assertTrue($this->userExists($target));

        $this->login($actor, 'editor', ['users.list', 'users.delete']);
        $this->send('POST', '/admin/bulk/users', $body);
        self::assertFalse($this->userExists($target));
    }

    public function testAdminCannotCreateSuperAdmin(): void
    {
        $this->login($this->createUser('boss@example.com', 'admin'), 'admin', ['users.list', 'users.create']);
        $this->send('POST', '/admin/users', [
            'name'                  => 'Escalated',
            'email'                 => 'escalated@example.com',
            'password'              => 'Str0ng!pass',
            'password_confirmation' => 'Str0ng!pass',
            'role'                  => 'super_admin',
        ]);

        self::assertFalse($this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users WHERE email = ?', ['escalated@example.com']));
    }

    public function testUserEditorCannotTakeOverAnAdmin(): void
    {
        $admin = $this->createUser('victim-admin@example.com', 'admin');
        $this->login($this->createUser('helpdesk@example.com', 'editor'), 'editor', ['users.list', 'users.edit']);

        $this->send('PUT', '/admin/users/' . $admin, [
            'name'      => 'Victim',
            'email'     => 'victim-admin@example.com',
            'is_active' => '1',
            'password'  => 'Attack3r!pass',
        ]);

        $hash = (string) $this->db->fetchOne('SELECT password FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$admin]);
        self::assertFalse(password_verify('Attack3r!pass', $hash));
    }

    public function testDataExportLeavesOutOtherPeoplesFormSubmissions(): void
    {
        $id = $this->createUser('ann_lee@example.com', 'subscriber');
        $this->db->insert(VL_DB_PREFIX . 'forms', ['name' => 'Contact', 'slug' => 'export-contact', 'fields' => '[]']);
        $formId = (int) $this->db->lastInsertId();
        foreach (['ann_lee@example.com' => 'mine', 'joann_lee@example.com' => 'suffix', 'annxlee@example.com' => 'wildcard'] as $email => $note) {
            $this->db->insert(VL_DB_PREFIX . 'form_submissions', [
                'form_id' => $formId,
                'data'    => (string) json_encode(['email' => $email, 'message' => $note]),
            ]);
        }
        $this->setSetting('gdpr_download_enabled', '1');

        $this->login($id, 'subscriber');
        $export = json_decode((string) $this->send('GET', '/account/download-data')->getBody(), true);

        self::assertIsArray($export);
        self::assertSame(['mine'], array_column(array_column($export['forms'], 'data'), 'message'));
    }

    public function testDeletedAccountKeepsNoLoginOrProfileData(): void
    {
        $id = $this->createUser('leaving@example.com', 'subscriber', [
            'bio'             => 'About me',
            'display_name'    => 'Leaver',
            'sso_provider'    => 'google',
            'sso_provider_id' => 'g-1',
        ]);
        $this->login($id, 'subscriber');
        $this->send('POST', '/account/delete', ['confirm' => 'DELETE']);

        $row = $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$id]);
        self::assertIsArray($row);
        self::assertSame('Deleted User', $row['name']);
        foreach (['bio', 'display_name', 'sso_provider', 'sso_provider_id'] as $column) {
            self::assertNull($row[$column], $column);
        }
        self::assertSame(1, (int) $row['session_version']);
    }

    public function testTheUserListNeverContainsSecondFactorSecrets(): void
    {
        $id    = $this->createUser('secret@example.com', 'admin');
        $users = $this->app->getContainer()->get(\ValeApp\Domain\User\Repository\UserRepositoryInterface::class);
        $user  = $users->findById($id);
        self::assertNotNull($user);
        $user->setTwoFactorSecret('TOTPSECRETVALUE');
        $user->setTwoFactorEnabled(true);
        $user->setTwoFactorRecoveryCodes(['recovery-one', 'recovery-two']);
        $users->save($user);

        $this->login($this->createUser('reader@example.com', 'editor'), 'editor', ['users.list']);
        $response = $this->send('GET', '/admin/users');
        $html     = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('secret@example.com', $html);
        self::assertStringNotContainsString('TOTPSECRETVALUE', $html);
        self::assertStringNotContainsString('recovery-one', $html);
    }

    public function testRegeneratedRecoveryCodesAreShownOnce(): void
    {
        $id = $this->createUser('codes@example.com', 'subscriber');
        $this->login($this->createUser('root@example.com', 'super_admin'), 'super_admin');
        $this->send('PUT', '/admin/users/' . $id, [
            'name'                 => 'Codes',
            'email'                => 'codes@example.com',
            'regenerate_2fa_codes' => '1',
        ]);
        $codes = $_SESSION['two_factor_new_codes'] ?? [];

        self::assertCount(8, $codes);
        self::assertStringContainsString($codes[0], (string) $this->send('GET', '/admin/users')->getBody());
        self::assertStringNotContainsString($codes[0], (string) $this->send('GET', '/admin/users')->getBody());
    }

    public function testAUserManagerCannotHandOutMorePermissionsThanTheirOwn(): void
    {
        $this->createRole('user-manager', ['users.list', 'users.create', 'users.edit']);
        $this->createRole('role-manager', ['roles.manage']);
        $target = $this->createUser('promoted@example.com', 'subscriber');
        $this->login($this->createUser('manager@example.com', 'user-manager'), 'user-manager', ['users.list', 'users.create', 'users.edit']);

        $new = ['name' => 'New', 'password' => 'Str0ng!pass', 'password_confirmation' => 'Str0ng!pass'];
        $this->send('POST', '/admin/users', $new + ['email' => 'strong@example.com', 'role' => 'role-manager']);
        $this->send('POST', '/admin/users', $new + ['email' => 'weak@example.com', 'role' => 'subscriber']);
        $edit = ['name' => 'Promoted', 'email' => 'promoted@example.com', 'is_active' => '1'];
        $this->send('PUT', '/admin/users/' . $target, $edit + ['role' => 'role-manager']);

        self::assertFalse($this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users WHERE email = ?', ['strong@example.com']));
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users WHERE email = ?', ['weak@example.com']));
        self::assertSame('subscriber', $this->roleOf($target));

        $this->send('PUT', '/admin/users/' . $target, $edit + ['role' => 'user-manager']);
        self::assertSame('user-manager', $this->roleOf($target));
    }

    public function testAUserManagerCannotTakeOverAStrongerAccount(): void
    {
        $this->createRole('helpdesk', ['users.list', 'users.edit']);
        $victim = $this->createUser('strong-editor@example.com', 'editor');
        $this->login($this->createUser('desk@example.com', 'helpdesk'), 'helpdesk', ['users.list', 'users.edit']);
        $body = ['name' => 'Renamed', 'email' => 'strong-editor@example.com', 'is_active' => '1', 'role' => 'editor'];

        $this->send('PUT', '/admin/users/' . $victim, $body + ['password' => 'Attack3r!pass']);
        $this->send('PUT', '/admin/users/' . $victim, ['email' => 'attacker@example.com'] + $body);
        $row = $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$victim]);
        self::assertIsArray($row);
        self::assertFalse(password_verify('Attack3r!pass', (string) $row['password']));
        self::assertSame('strong-editor@example.com', $row['email']);
        self::assertSame('Test', $row['name']);

        // Changes that give no access to the account stay possible.
        $this->send('PUT', '/admin/users/' . $victim, $body);
        self::assertSame('Renamed', $this->db->fetchOne('SELECT name FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$victim]));
    }

    public function testRoleManagersCanOnlyGrantPermissionsTheyHold(): void
    {
        $roleId = $this->createRole('limited', ['posts.list']);
        $plugin = $this->permissionId('system.plugins');
        $list   = $this->permissionId('posts.list');
        $manage = $this->permissionId('roles.manage');
        $actor  = $this->createUser('roles@example.com', 'editor');

        $this->login($actor, 'editor', ['roles.manage']);
        $this->send('PUT', '/admin/roles/' . $roleId, ['name' => 'limited', 'permission_ids' => [$list, $plugin]]);
        self::assertSame(['posts.list'], $this->permissionsOf($roleId));
        $this->send('POST', '/admin/roles', ['name' => 'Backdoor', 'permission_ids' => [$plugin]]);
        self::assertFalse($this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . "roles WHERE slug = 'backdoor'"));

        // Existing permissions may stay, own ones may be added.
        $this->send('PUT', '/admin/roles/' . $roleId, ['name' => 'limited', 'permission_ids' => [$list, $manage]]);
        self::assertSame(['posts.list', 'roles.manage'], $this->permissionsOf($roleId));

        $this->login($actor, 'super_admin');
        $this->send('PUT', '/admin/roles/' . $roleId, ['name' => 'limited', 'permission_ids' => [$plugin]]);
        self::assertSame(['system.plugins'], $this->permissionsOf($roleId));
    }

    public function testDeletingAnAccountEndsNewsletterSignUpsMadeWithItsAddress(): void
    {
        $own        = $this->createUser('Reader1@example.com', 'subscriber');
        $anonymized = $this->createUser('reader2@example.com', 'subscriber');
        foreach (['reader1@example.com', 'reader2@example.com', 'other@example.com'] as $i => $email) {
            $this->db->insert(VL_DB_PREFIX . 'newsletter_subscribers', [
                'email'  => $email,
                'status' => 'active',
                'token'  => 'deletion-token-' . $i,
            ]);
        }

        $this->login($own, 'subscriber');
        $this->send('POST', '/account/delete', ['confirm' => 'DELETE']);
        $this->login($this->createUser('root2@example.com', 'super_admin'), 'super_admin');
        $this->send('POST', '/admin/users/' . $anonymized . '/anonymize');

        $status = $this->db->fetchAllKeyValue('SELECT email, status FROM ' . VL_DB_PREFIX . "newsletter_subscribers WHERE token LIKE 'deletion-token-%'");
        self::assertSame('unsubscribed', $status['reader1@example.com']);
        self::assertSame('unsubscribed', $status['reader2@example.com']);
        self::assertSame('active', $status['other@example.com']);
    }

    /** @param string[] $permissions */
    private function createRole(string $slug, array $permissions): int
    {
        $this->db->insert(VL_DB_PREFIX . 'roles', ['slug' => $slug, 'name' => $slug]);
        $roleId = (int) $this->db->lastInsertId();
        foreach ($permissions as $permission) {
            $this->db->insert(VL_DB_PREFIX . 'role_permissions', [
                'role_id'       => $roleId,
                'permission_id' => $this->permissionId($permission),
            ]);
        }

        return $roleId;
    }

    private function permissionId(string $slug): int
    {
        $id = $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'permissions WHERE slug = ?', [$slug]);
        self::assertNotFalse($id, 'Seeded permission missing: ' . $slug);

        return (int) $id;
    }

    /** @return string[] */
    private function permissionsOf(int $roleId): array
    {
        return $this->db->fetchFirstColumn(
            'SELECT p.slug FROM ' . VL_DB_PREFIX . 'permissions p INNER JOIN ' . VL_DB_PREFIX
            . 'role_permissions rp ON rp.permission_id = p.id WHERE rp.role_id = ? ORDER BY p.slug',
            [$roleId],
        );
    }

    private function roleOf(int $userId): string
    {
        return (string) $this->db->fetchOne(
            'SELECT r.slug FROM ' . VL_DB_PREFIX . 'roles r INNER JOIN ' . VL_DB_PREFIX
            . 'user_roles ur ON ur.role_id = r.id WHERE ur.user_id = ?',
            [$userId],
        );
    }

    /** @param array<string, mixed> $extra */
    private function createUser(string $email, string $role, array $extra = []): int
    {
        $this->db->insert(VL_DB_PREFIX . 'users', $extra + [
            'email'             => $email,
            'password'          => password_hash('Curr3nt!pass', PASSWORD_BCRYPT, ['cost' => 4]),
            'name'              => 'Test',
            'email_verified_at' => '2026-01-01 00:00:00',
        ]);
        $id     = (int) $this->db->lastInsertId();
        $roleId = $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'roles WHERE slug = ?', [$role]);
        self::assertNotFalse($roleId, 'Seeded role missing: ' . $role);
        $this->db->insert(VL_DB_PREFIX . 'user_roles', ['user_id' => $id, 'role_id' => (int) $roleId]);

        return $id;
    }

    /** @param string[] $permissions */
    private function login(int $userId, string $role, array $permissions = []): void
    {
        $_SESSION = [
            'user_id'          => $userId,
            'user_role'        => $role,
            'user_permissions' => $permissions,
            '_csrf_tokens'     => 'account-test-token',
        ];
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $path, array $body = []): ResponseInterface
    {
        return $this->app->handle(
            (new RequestFactory())->createRequest($method, $path)
                ->withHeader('X-CSRF-Token', 'account-test-token')
                ->withParsedBody($body),
        );
    }

    private function userExists(int $id): bool
    {
        return $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$id]) !== false;
    }

    private function setSetting(string $key, string $value): void
    {
        $this->app->getContainer()->get(\ValeApp\Infrastructure\Persistence\DbalSettingsRepository::class)->set($key, $value);
    }
}
