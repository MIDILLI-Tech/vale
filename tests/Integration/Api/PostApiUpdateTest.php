<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * PUT promises that omitted fields keep their value. That matters most for the
 * address of a post and for the tags restricting who may read it.
 */
#[CoversNothing]
final class PostApiUpdateTest extends TestCase
{
    private static string $dbPath;
    private App $app;
    private Connection $db;

    public static function setUpBeforeClass(): void
    {
        self::$dbPath = sys_get_temp_dir() . '/vlc_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['APP_KEY']   = bin2hex(random_bytes(32));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$dbPath;
        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$dbPath);

        (new \Phinx\Wrapper\TextWrapper(new \Phinx\Console\PhinxApplication(), [
            'configuration' => dirname(__DIR__, 3) . '/phinx.php',
            'environment'   => 'default',
        ]))->getMigrate();
    }

    public static function tearDownAfterClass(): void
    {
        gc_collect_cycles();
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink(self::$dbPath . $suffix);
        }
    }

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION  = [];
        $this->app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->db  = $this->app->getContainer()->get(Connection::class);
        foreach (['posts', 'user_roles', 'users', 'api_tokens'] as $table) {
            $this->db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . $table);
        }
        $this->db->insert(VL_DB_PREFIX . 'users', [
            'id' => 1, 'email' => 'a@example.com', 'password' => 'x', 'name' => 'Author', 'is_active' => 1,
        ]);
        if ($this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . "roles WHERE slug = 'super_admin'") === false) {
            $this->db->insert(VL_DB_PREFIX . 'roles', ['slug' => 'super_admin', 'name' => 'Super Admin', 'created_at' => date('Y-m-d H:i:s')]);
        }
        $this->db->executeStatement(
            'INSERT INTO ' . VL_DB_PREFIX . 'user_roles (user_id, role_id, created_at) SELECT ?, id, CURRENT_TIMESTAMP FROM '
            . VL_DB_PREFIX . "roles WHERE slug = 'super_admin'",
            [1],
        );
        $this->db->insert(VL_DB_PREFIX . 'api_tokens', [
            'user_id' => 1, 'name' => 'CI', 'token' => hash('sha256', 'ci-token'), 'abilities' => 'write:posts,delete:posts',
        ]);
        $this->db->insert(VL_DB_PREFIX . 'posts', [
            'id'             => 1,
            'author_id'      => 1,
            'title'          => 'Release notes',
            'slug'           => 'downloads',
            'body'           => '<p>1.0</p>',
            'content_type'   => 'post',
            'status'         => 'published',
            'published_at'   => '2026-01-01 10:00:00',
            'comment_status' => 'disabled',
            'access_tags'    => '["members"]',
            'language'       => 'en',
        ]);
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, array $body = [], string $token = 'ci-token'): ResponseInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, '/api/v1/posts/1', ['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeader('Authorization', 'Bearer ' . $token)
            ->withHeader('Content-Type', 'application/json');
        $request->getBody()->write((string) json_encode($body));
        $request->getBody()->rewind();

        return $this->app->handle($request);
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        return $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'posts WHERE id = 1') ?: [];
    }

    public function testChangingTheBodyKeepsEverythingElse(): void
    {
        $before   = $this->row();
        $response = $this->send('PUT', ['body' => '<p>2.0</p>']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $after = $this->row();
        self::assertSame('<p>2.0</p>', $after['body']);

        $same = ['title', 'slug', 'status', 'published_at', 'comment_status', 'access_tags', 'parent_id', 'sort_order'];
        foreach ($same as $column) {
            self::assertSame($before[$column], $after[$column], $column);
        }
    }

    public function testAnUpdateKeepsTheExpiryAndNeverRevivesAnExpiredPost(): void
    {
        $table  = VL_DB_PREFIX . 'posts';
        $future = date('Y-m-d H:i:00', time() + 86400);
        $this->db->update($table, ['expires_at' => $future], ['id' => 1]);
        self::assertSame(200, $this->send('PUT', ['body' => 'x'])->getStatusCode());
        self::assertSame($future, $this->row()['expires_at']);

        $this->db->update($table, ['expires_at' => '2026-02-01 10:00:00'], ['id' => 1]);
        self::assertSame(200, $this->send('PUT', ['body' => 'y'])->getStatusCode());
        self::assertSame('expired', $this->row()['status']);
    }

    public function testAnUnknownTokenChangesNothing(): void
    {
        self::assertSame(401, $this->send('PUT', ['body' => 'x'], 'wrong')->getStatusCode());
        self::assertSame('<p>1.0</p>', $this->row()['body']);
    }

    public function testAReadingTokenDoesNotGetMembersOnlyText(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'api_tokens', [
            'user_id' => 1, 'name' => 'Reader', 'token' => hash('sha256', 'reader'), 'abilities' => 'read:posts',
        ]);
        $get = function (string $path, string $token): array {
            $request = (new ServerRequestFactory())
                ->createServerRequest('GET', $path, ['REMOTE_ADDR' => '198.51.100.7'])
                ->withHeader('Authorization', 'Bearer ' . $token);

            return json_decode((string) $this->app->handle($request)->getBody(), true)['data'];
        };

        foreach ([$get('/api/v1/posts/downloads', 'reader'), $get('/api/v1/posts', 'reader')[0]] as $post) {
            self::assertTrue($post['restricted']);
            self::assertNull($post['body']);
        }

        $this->db->update(VL_DB_PREFIX . 'api_tokens', ['abilities' => 'read:posts,write:posts'], ['name' => 'Reader']);
        self::assertSame('<p>1.0</p>', $get('/api/v1/posts/downloads', 'reader')['body']);

        $this->db->update(VL_DB_PREFIX . 'api_tokens', ['abilities' => 'read:posts'], ['name' => 'Reader']);
        $this->db->update(VL_DB_PREFIX . 'posts', ['access_tags' => '[]'], ['id' => 1]);
        $public = $get('/api/v1/posts/downloads', 'reader');
        self::assertFalse($public['restricted']);
        self::assertSame('<p>1.0</p>', $public['body']);
    }

    public function testATokenEndsWithTheRightsOfItsOwner(): void
    {
        $this->db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . 'user_roles WHERE user_id = 1');

        self::assertSame(401, $this->send('PUT', ['body' => 'x'])->getStatusCode());
        self::assertSame('<p>1.0</p>', $this->row()['body']);
    }

    public function testDeletingRunsTheDeleteListeners(): void
    {
        $response = $this->send('DELETE');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $this->row());
    }
}
