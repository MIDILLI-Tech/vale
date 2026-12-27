<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Front;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

/**
 * The comment form is hidden for closed or unpublished entries, but the
 * endpoint is public and must apply the same rules itself.
 */
#[CoversNothing]
final class CommentRulesTest extends TestCase
{
    private static string $dbPath;
    private static int $requests = 0;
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
        $_SESSION = ['_csrf_tokens' => 'comment-csrf'];

        $this->app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->db  = $this->app->getContainer()->get(Connection::class);
        foreach (['comments', 'posts', 'users', 'settings'] as $table) {
            $this->db->executeStatement('DELETE FROM ' . VL_DB_PREFIX . $table);
        }
        $this->db->insert(VL_DB_PREFIX . 'users', ['id' => 1, 'email' => 'a@example.com', 'password' => 'x', 'name' => 'Author']);
        $this->seedPost(1, 'published', 'enabled');
        $this->seedPost(2, 'published', 'disabled');
        $this->seedPost(3, 'draft', 'enabled');
    }

    private function seedPost(int $id, string $status, string $commentStatus): void
    {
        $this->db->insert(VL_DB_PREFIX . 'posts', [
            'id'             => $id,
            'author_id'      => 1,
            'title'          => 'Post ' . $id,
            'slug'           => 'post-' . $id,
            'content_type'   => 'post',
            'status'         => $status,
            'comment_status' => $commentStatus,
            'language'       => 'en',
        ]);
    }

    /** @param array<string, mixed> $fields */
    private function comment(array $fields): int
    {
        // One address per request: the form limiter allows three a minute.
        $ip       = '198.51.100.' . ++self::$requests;
        $response = $this->app->handle((new ServerRequestFactory())->createServerRequest('POST', '/comments', ['REMOTE_ADDR' => $ip])
            ->withHeader('X-CSRF-Token', 'comment-csrf')
            ->withParsedBody($fields + [
                'entity_type'  => 'post',
                'entity_id'    => 1,
                'content'      => 'Hello',
                'author_name'  => 'Guest',
                'author_email' => 'guest@example.com',
            ]));

        self::assertSame(302, $response->getStatusCode());

        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'comments');
    }

    public function testAnOpenPostAcceptsAComment(): void
    {
        self::assertSame(1, $this->comment([]));
    }

    public function testClosedAndUnpublishedPostsDoNot(): void
    {
        self::assertSame(0, $this->comment(['entity_id' => 2]));
        self::assertSame(0, $this->comment(['entity_id' => 3]));
        self::assertSame(0, $this->comment(['entity_id' => 999]));
        self::assertSame(0, $this->comment(['content' => ['nested']]));
    }

    public function testPostsRefuseLocalCommentsWhileAnExternalServiceIsActive(): void
    {
        $settings = $this->app->getContainer()->get(SettingsRepositoryInterface::class);
        $settings->set('comment_system', 'giscus');

        try {
            self::assertSame(0, $this->comment([]));
        } finally {
            // The repository caches settings for the whole process.
            $settings->set('comment_system', 'local');
        }
    }

    public function testAReplyMustBelongToTheSameEntry(): void
    {
        $this->seedPost(4, 'published', 'enabled');
        self::assertSame(1, $this->comment(['entity_id' => 4]));
        $parentId = (int) $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'comments');

        self::assertSame(1, $this->comment(['entity_id' => 1, 'parent_id' => $parentId]));
        self::assertSame(2, $this->comment(['entity_id' => 4, 'parent_id' => $parentId]));
    }

    public function testEditingKeepsTheLengthLimit(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'comments', [
            'entity_type'  => 'post',
            'entity_id'    => 1,
            'user_id'      => 1,
            'author_name'  => 'Author',
            'author_email' => 'a@example.com',
            'body'         => 'Original',
            'status'       => 'approved',
        ]);
        $id                  = (int) $this->db->lastInsertId();
        $_SESSION['user_id'] = 1;

        try {
            self::assertSame('Original', $this->editComment($id, str_repeat('a', 10001)));
            self::assertSame('Changed', $this->editComment($id, 'Changed'));
        } finally {
            unset($_SESSION['user_id']);
        }
    }

    private function editComment(int $id, string $content): string
    {
        $path = '/comments/' . $id . '/edit';
        $this->app->handle((new ServerRequestFactory())->createServerRequest('POST', $path, ['REMOTE_ADDR' => '198.51.100.' . ++self::$requests])
            ->withHeader('X-CSRF-Token', 'comment-csrf')
            ->withParsedBody(['content' => $content]));

        return (string) $this->db->fetchOne('SELECT body FROM ' . VL_DB_PREFIX . 'comments WHERE id = ?', [$id]);
    }
}
