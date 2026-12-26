<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Admin;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use ValeApp\App\Commands\UserDeleteCommand;
use ValeApp\Application\Auth\RegisterUseCase;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;

#[CoversNothing]
final class UserDeletionKeepsContentTest extends TestCase
{
    private App $app;
    private DbalConnection $db;
    private static string $testDbPath;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vlud_' . bin2hex(random_bytes(8)) . '.sqlite';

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

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;
        $this->db  = $app->getContainer()->get(DbalConnection::class);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function createUser(string $email): int
    {
        $this->db->insert(VL_DB_PREFIX . 'users', ['email' => $email, 'password' => 'unused', 'name' => $email]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array{post:int, revision:int, media:int} */
    private function createContent(int $userId): array
    {
        $post = $this->insert('posts', [
            'author_id'    => $userId,
            'content_type' => 'post',
            'title'        => 'Kept',
            'slug'         => 'kept-' . $userId,
            'status'       => 'published',
        ]);

        return [
            'post'     => $post,
            'revision' => $this->insert('revisions', ['post_id' => $post, 'author_id' => $userId, 'title' => 'Old', 'body' => 'Old']),
            'media'    => $this->insert('media', [
                'user_id'       => $userId,
                'filename'      => 'kept.jpg',
                'original_name' => 'kept.jpg',
                'path'          => 'kept-' . $userId . '.jpg',
                'mime_type'     => 'image/jpeg',
                'size'          => 1,
            ]),
        ];
    }

    private function insert(string $table, array $row): int
    {
        $this->db->insert(VL_DB_PREFIX . $table, $row);

        return (int) $this->db->lastInsertId();
    }

    /** @param array{post:int, revision:int, media:int} $content */
    private function assertOwner(int $userId, array $content): void
    {
        $owners = [
            $this->db->fetchOne('SELECT author_id FROM ' . VL_DB_PREFIX . 'posts WHERE id = ?', [$content['post']]),
            $this->db->fetchOne('SELECT author_id FROM ' . VL_DB_PREFIX . 'revisions WHERE id = ?', [$content['revision']]),
            $this->db->fetchOne('SELECT user_id FROM ' . VL_DB_PREFIX . 'media WHERE id = ?', [$content['media']]),
        ];

        self::assertSame([$userId, $userId, $userId], array_map(intval(...), $owners));
    }

    private function exists(int $userId): bool
    {
        return $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$userId]) !== false;
    }

    private function loginAsAdmin(): int
    {
        $adminId                  = $this->createUser('admin-' . bin2hex(random_bytes(4)) . '@example.com');
        $_SESSION['user_id']      = $adminId;
        $_SESSION['user_role']    = 'super_admin';
        $_SESSION['user']         = ['id' => $adminId, 'email' => 'admin@example.com', 'role' => 'super_admin'];
        $_SESSION['_csrf_tokens'] = 'delete-test-csrf-token';

        return $adminId;
    }

    public function testSingleAndBulkDeletionHandTheContentToTheAdmin(): void
    {
        $adminId       = $this->loginAsAdmin();
        $single        = $this->createUser('single@example.com');
        $bulk          = $this->createUser('bulk@example.com');
        $singleContent = $this->createContent($single);
        $bulkContent   = $this->createContent($bulk);

        $this->app->handle((new RequestFactory())->createRequest('DELETE', '/admin/users/' . $single)
            ->withHeader('X-CSRF-Token', 'delete-test-csrf-token'));
        $this->app->handle((new RequestFactory())->createRequest('POST', '/admin/bulk/users')
            ->withHeader('X-CSRF-Token', 'delete-test-csrf-token')
            ->withParsedBody(['action' => 'delete', 'ids' => json_encode([$bulk])]));

        self::assertFalse($this->exists($single));
        self::assertFalse($this->exists($bulk));
        $this->assertOwner($adminId, $singleContent);
        $this->assertOwner($adminId, $bulkContent);
    }

    public function testTheCommandNeedsANewOwnerForExistingContent(): void
    {
        $author  = $this->createUser('author@example.com');
        $heir    = $this->createUser('heir@example.com');
        $content = $this->createContent($author);
        $command = new UserDeleteCommand($this->db, new PasswordHasher());
        $output  = new BufferedOutput();

        self::assertSame(1, $command->run(new ArrayInput(['--email' => 'author@example.com', '--force' => true]), $output));
        self::assertStringContainsString('--reassign-to', $output->fetch());
        $this->assertOwner($author, $content);

        $input = new ArrayInput(['--email' => 'author@example.com', '--force' => true, '--reassign-to' => 'heir@example.com']);
        self::assertSame(0, $command->run($input, $output));
        self::assertFalse($this->exists($author));
        $this->assertOwner($heir, $content);
    }

    public function testRegistrationAnnouncesTheNewSubscriberOnce(): void
    {
        $container = $this->app->getContainer();
        $created   = [];
        $container->get(EventDispatcherInterface::class)->addAction(
            'subscriber.created',
            static function (Subscriber $subscriber) use (&$created): void {
                $created[] = [$subscriber->getEmail(), $subscriber->getStatus()];
            },
        );

        $container->get(RegisterUseCase::class)->execute([
            'name'                  => 'New',
            'email'                 => 'new@example.com',
            'password'              => 'Str0ng!Passw0rd',
            'password_confirmation' => 'Str0ng!Passw0rd',
        ]);

        self::assertSame([['new@example.com', 'pending']], $created);
    }
}
