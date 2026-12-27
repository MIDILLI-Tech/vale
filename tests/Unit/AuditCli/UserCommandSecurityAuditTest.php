<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;
use ValeApp\App\Commands\UserActivateCommand;
use ValeApp\App\Commands\UserDeleteCommand;
use ValeApp\App\Commands\UserResetPasswordCommand;
use ValeApp\App\Commands\UserSetRoleCommand;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;

#[CoversNothing]
final class UserCommandSecurityAuditTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->db = $this->makeDb();
    }

    private Connection $db;

    private function makeDb(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $p  = VL_DB_PREFIX;

        $db->executeStatement("CREATE TABLE {$p}users (
            id INTEGER PRIMARY KEY, email TEXT, password TEXT, name TEXT, avatar TEXT,
            is_active INTEGER DEFAULT 1, email_verified_at TEXT, verification_token TEXT,
            verification_token_expires_at TEXT, billing_address TEXT, shipping_address TEXT,
            bio TEXT, display_name TEXT, sso_provider TEXT, sso_provider_id TEXT,
            two_factor_enabled INTEGER DEFAULT 0, two_factor_secret TEXT,
            two_factor_recovery_codes TEXT, session_version INTEGER DEFAULT 0,
            locale TEXT, updated_at TEXT, created_at TEXT
        )");
        $db->executeStatement("CREATE TABLE {$p}roles (id INTEGER PRIMARY KEY, slug TEXT)");
        $db->executeStatement("CREATE TABLE {$p}user_roles (user_id INTEGER, role_id INTEGER, created_at TEXT)");
        $db->executeStatement("CREATE TABLE {$p}password_resets (id INTEGER PRIMARY KEY, user_id INTEGER, token TEXT, expires_at TEXT)");
        $db->executeStatement("CREATE TABLE {$p}api_tokens (id INTEGER PRIMARY KEY, user_id INTEGER)");
        $db->insert("{$p}api_tokens", ['user_id' => 7]);
        $db->executeStatement("CREATE TABLE {$p}comments (id INTEGER PRIMARY KEY, user_id INTEGER, author_name TEXT, author_ip TEXT, author_url TEXT)");
        $db->executeStatement("CREATE TABLE {$p}newsletter_subscribers (id INTEGER PRIMARY KEY, user_id INTEGER, email TEXT, status TEXT)");
        $db->executeStatement("CREATE TABLE {$p}orders (id INTEGER PRIMARY KEY, user_id INTEGER)");
        $db->executeStatement("CREATE TABLE {$p}user_subscriptions (id INTEGER PRIMARY KEY, user_id INTEGER, gateway TEXT, gateway_subscription_id TEXT, status TEXT, updated_at TEXT)");
        $db->executeStatement("CREATE TABLE {$p}posts (id INTEGER PRIMARY KEY, author_id INTEGER)");
        $db->executeStatement("CREATE TABLE {$p}media (id INTEGER PRIMARY KEY, user_id INTEGER)");

        $db->insert("{$p}users", [
            'id'                        => 7,
            'email'                     => 'alice@example.com',
            'password'                  => 'old-hash',
            'name'                      => 'Alice',
            'avatar'                    => 'avatars/alice.png',
            'is_active'                 => 1,
            'bio'                       => 'My bio',
            'display_name'              => 'Ali',
            'sso_provider'              => 'google',
            'sso_provider_id'           => 'g-123',
            'two_factor_enabled'        => 1,
            'two_factor_secret'         => 'TOTPSECRET',
            'two_factor_recovery_codes' => '["code1","code2"]',
            'session_version'           => 0,
        ]);
        $db->insert("{$p}roles", ['id' => 1, 'slug' => 'super_admin']);
        $db->insert("{$p}roles", ['id' => 2, 'slug' => 'editor']);
        $db->insert("{$p}user_roles", ['user_id' => 7, 'role_id' => 1]);

        return $db;
    }


    /** @param array<string, mixed> $input @param list<string> $answers */
    private function runCommand(Command $command, array $input = [], array $answers = []): int
    {
        $command->setHelperSet(new HelperSet([new QuestionHelper()]));
        $tester = new CommandTester($command);
        if ($answers !== []) {
            $tester->setInputs($answers);
        }

        return $tester->execute($input);
    }

    private function userRow(string $column): mixed
    {
        return $this->db->fetchOne('SELECT ' . $column . ' FROM ' . VL_DB_PREFIX . 'users WHERE id = 7');
    }

    private function subscriptionService(): SubscriptionService
    {
        return new SubscriptionService(
            $this->db,
            $this->createStub(SubscriberRepositoryInterface::class),
            $this->createStub(PlanRepositoryInterface::class),
        );
    }

    public function testResetPasswordInvalidatesActiveSessions(): void
    {
        $exit = $this->runCommand(new UserResetPasswordCommand($this->db, new PasswordHasher()), ['--email' => 'alice@example.com'], ['newpass123', 'newpass123']);

        self::assertSame(0, $exit);
        self::assertSame(1, (int) $this->userRow('session_version'));
    }

    public function testResetPasswordClearsOutstandingResetTokens(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'password_resets', [
            'user_id'    => 7,
            'token'      => 'stale-token',
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
        ]);

        $exit = $this->runCommand(new UserResetPasswordCommand($this->db, new PasswordHasher()), ['--email' => 'alice@example.com'], ['newpass123', 'newpass123']);

        self::assertSame(0, $exit);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'password_resets WHERE user_id = 7'));
    }

    public function testDeactivateCommandInvalidatesActiveSessions(): void
    {
        $exit = $this->runCommand(new UserActivateCommand($this->db), ['--email' => 'alice@example.com', '--deactivate' => true]);

        self::assertSame(0, $exit);
        self::assertSame(0, (int) $this->userRow('is_active'));
        self::assertSame(1, (int) $this->userRow('session_version'));
    }

    public function testSetRoleCommandInvalidatesActiveSessions(): void
    {
        $exit = $this->runCommand(new UserSetRoleCommand($this->db), ['--email' => 'alice@example.com', '--role' => 'editor']);

        self::assertSame(0, $exit);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT role_id FROM ' . VL_DB_PREFIX . 'user_roles WHERE user_id = 7'));
        self::assertSame(1, (int) $this->userRow('session_version'));
    }

    public function testAnonymizeKillsActiveSessions(): void
    {
        $exit = $this->runCommand(new UserDeleteCommand($this->db, new PasswordHasher()), ['--email' => 'alice@example.com'], ['yes']);

        self::assertSame(0, $exit);
        self::assertSame(0, (int) $this->userRow('is_active'));
        self::assertSame(1, (int) $this->userRow('session_version'));
    }

    public function testAnonymizeClearsSecretsAndResetTokens(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'password_resets', [
            'user_id'    => 7,
            'token'      => 'stale-token',
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
        ]);

        $exit = $this->runCommand(new UserDeleteCommand($this->db, new PasswordHasher()), ['--email' => 'alice@example.com'], ['yes']);

        self::assertSame(0, $exit);
        self::assertSame(0, (int) $this->userRow('two_factor_enabled'));
        self::assertNull($this->userRow('two_factor_secret'));
        self::assertNull($this->userRow('two_factor_recovery_codes'));
        self::assertNull($this->userRow('sso_provider'));
        self::assertNull($this->userRow('sso_provider_id'));
        self::assertNull($this->userRow('bio'));
        self::assertNull($this->userRow('display_name'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'password_resets WHERE user_id = 7'));
    }

    public function testAnonymizeAnonymizesComments(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'comments', [
            'id'          => 5,
            'user_id'     => 7,
            'author_name' => 'Alice',
            'author_ip'   => '198.51.100.4',
            'author_url'  => 'https://alice.example',
        ]);

        $exit = $this->runCommand(new UserDeleteCommand($this->db, new PasswordHasher()), ['--email' => 'alice@example.com'], ['yes']);

        self::assertSame(0, $exit);
        $comment = $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'comments WHERE id = 5');
        self::assertSame('Deleted User', $comment['author_name']);
        self::assertNull($comment['author_ip']);
        self::assertNull($comment['author_url']);
        self::assertNull($comment['user_id']);
    }

    public function testAnonymizeUnsubscribesNewsletterAndEndsSubscriptions(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'newsletter_subscribers', [
            'id' => 1, 'user_id' => 7, 'email' => 'ALICE@example.com', 'status' => 'active',
        ]);
        $this->db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'id' => 1, 'user_id' => 7, 'gateway' => 'stripe', 'gateway_subscription_id' => 'LIFETIME-1', 'status' => 'active',
        ]);

        $command = new UserDeleteCommand($this->db, new PasswordHasher(), null, $this->subscriptionService());
        $exit    = $this->runCommand($command, ['--email' => 'alice@example.com'], ['yes']);

        self::assertSame(0, $exit);
        self::assertSame('unsubscribed', $this->db->fetchOne('SELECT status FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE id = 1'));
        self::assertSame('cancelled', $this->db->fetchOne('SELECT status FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE id = 1'));
    }

    public function testForceDeleteCleansCommentsOrdersAndNewsletter(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'comments', [
            'id' => 5, 'user_id' => 7, 'author_name' => 'Alice', 'author_ip' => '198.51.100.4', 'author_url' => 'https://alice.example',
        ]);
        $this->db->insert(VL_DB_PREFIX . 'orders', ['id' => 3, 'user_id' => 7]);
        $this->db->insert(VL_DB_PREFIX . 'newsletter_subscribers', [
            'id' => 1, 'user_id' => 7, 'email' => 'alice@example.com', 'status' => 'active',
        ]);

        $command = new UserDeleteCommand($this->db, new PasswordHasher(), null, $this->subscriptionService());
        $exit    = $this->runCommand($command, ['--email' => 'alice@example.com', '--force' => true]);

        self::assertSame(0, $exit);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'users WHERE id = 7'));
        $comment = $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'comments WHERE id = 5');
        self::assertSame('Deleted User', $comment['author_name']);
        self::assertNull($comment['user_id']);
        self::assertNull($this->db->fetchOne('SELECT user_id FROM ' . VL_DB_PREFIX . 'orders WHERE id = 3'));
        self::assertSame('unsubscribed', $this->db->fetchOne('SELECT status FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE id = 1'));
    }

    public function testForceDeleteClearsResetTokensAndSubscriptions(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'password_resets', [
            'user_id' => 7, 'token' => 'stale', 'expires_at' => date('Y-m-d H:i:s', time() + 3600),
        ]);
        $this->db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'id' => 1, 'user_id' => 7, 'gateway' => 'stripe', 'gateway_subscription_id' => 'LIFETIME-2', 'status' => 'active',
        ]);

        $command = new UserDeleteCommand($this->db, new PasswordHasher(), null, $this->subscriptionService());
        $exit    = $this->runCommand($command, ['--email' => 'alice@example.com', '--force' => true]);

        self::assertSame(0, $exit);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'password_resets WHERE user_id = 7'));
        self::assertSame('cancelled', $this->db->fetchOne('SELECT status FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE id = 1'));
    }
}
