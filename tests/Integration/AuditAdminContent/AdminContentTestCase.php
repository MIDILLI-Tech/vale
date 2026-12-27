<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminContent;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;

#[CoversNothing]
abstract class AdminContentTestCase extends TestCase
{
    protected static string $testDbPath = '';
    protected App $app;
    protected DbalConnection $db;
    protected string $csrf  = 'audit-csrf';
    private static int $seq = 0;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_audit_admin_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['APP_KEY']   = bin2hex(random_bytes(32));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$testDbPath;

        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$testDbPath);

        $phinxApp = new \Phinx\Console\PhinxApplication();
        $wrapper  = new \Phinx\Wrapper\TextWrapper($phinxApp, [
            'configuration' => dirname(__DIR__, 3) . '/phinx.php',
            'environment'   => 'default',
        ]);
        $wrapper->getMigrate();
        $wrapper->getSeed();
    }

    public static function tearDownAfterClass(): void
    {
        gc_collect_cycles();
        clearstatcache();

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

        $_ENV['APP_KEY'] = $_ENV['APP_KEY'] ?? bin2hex(random_bytes(32));
        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$testDbPath);

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;
        $this->db  = $app->getContainer()->get(DbalConnection::class);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** @param string[] $permissions */
    protected function createUser(string $role = 'editor', array $permissions = [], string $name = 'Audit User'): int
    {
        $email = 'audit-' . (++self::$seq) . '-' . bin2hex(random_bytes(3)) . '@example.com';
        $this->db->insert(VL_DB_PREFIX . 'users', [
            'email'    => $email,
            'password' => 'unused',
            'name'     => $name,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @param string[] $permissions */
    protected function login(int $userId, string $role = 'editor', array $permissions = []): void
    {
        $_SESSION = [
            'user_id'          => $userId,
            'user_role'        => $role,
            'user_permissions' => $permissions,
            '_csrf_tokens'     => $this->csrf,
        ];
    }

    /** @param array<string, string> $headers */
    protected function send(string $method, string $path, ?array $body = null, array $headers = []): ResponseInterface
    {
        $request = (new RequestFactory())->createRequest($method, $path);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }

        return $this->app->handle($request);
    }

    /** @return array<string, string> */
    protected function csrfHeaders(): array
    {
        return ['X-CSRF-Token' => $this->csrf];
    }

    protected function insertPost(string $contentType, string $status, int $authorId, array $overrides = []): int
    {
        $slug = 'audit-' . $contentType . '-' . bin2hex(random_bytes(4));
        $this->db->insert(VL_DB_PREFIX . 'posts', array_merge([
            'content_type' => $contentType,
            'language'     => 'en',
            'author_id'    => $authorId,
            'title'        => 'Audit ' . ucfirst($contentType) . ' ' . bin2hex(random_bytes(2)),
            'slug'         => $slug,
            'body'         => '<p>Body</p>',
            'status'       => $status,
            'created_at'   => date('Y-m-d H:i:s'),
        ], $overrides));

        return (int) $this->db->lastInsertId();
    }

    protected function insertRevision(int $postId, int $authorId, string $title = 'Old title', string $body = '<p>Old body</p>', int $number = 1): int
    {
        $this->db->insert(VL_DB_PREFIX . 'revisions', [
            'post_id'         => $postId,
            'author_id'       => $authorId,
            'title'           => $title,
            'body'            => $body,
            'excerpt'         => null,
            'revision_number' => $number,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->lastInsertId();
    }

    protected function insertContentType(string $slug, string $name, bool $system = false): int
    {
        $this->db->insert(VL_DB_PREFIX . 'content_types', [
            'slug'         => $slug,
            'route_prefix' => null,
            'name'         => $name,
            'description'  => null,
            'icon'         => 'document-text',
            'supports'     => json_encode(['title', 'editor', 'categories', 'tags', 'revisions']),
            'field_schema' => '[]',
            'is_system'    => $system ? 1 : 0,
            'is_active'    => 1,
            'created_at'   => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->lastInsertId();
    }

    protected function insertForm(string $name, string $slug, string $language = 'en', ?int $translationOf = null): int
    {
        $this->db->insert(VL_DB_PREFIX . 'forms', [
            'name'           => $name,
            'slug'           => $slug,
            'language'       => $language,
            'translation_of' => $translationOf,
            'fields'         => '[]',
            'settings'       => '{}',
            'enabled'        => 1,
            'created_at'     => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->lastInsertId();
    }

    protected function insertSubmission(int $formId, string $email = 's@example.com'): int
    {
        $this->db->insert(VL_DB_PREFIX . 'form_submissions', [
            'form_id'         => $formId,
            'data'            => json_encode(['email' => $email]),
            'submitter_email' => $email,
            'is_read'         => 0,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->lastInsertId();
    }
}
