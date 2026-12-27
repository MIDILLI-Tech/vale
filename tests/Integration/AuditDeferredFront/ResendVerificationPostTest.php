<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditDeferredFront;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use ValeApp\Infrastructure\Security\RateLimiter;

#[CoversNothing]
final class ResendVerificationPostTest extends TestCase
{
    private App $app;
    private Connection $db;
    private static string $testDbPath;
    private static string $rateLimitDir;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath   = sys_get_temp_dir() . '/vl_resend_audit_' . bin2hex(random_bytes(8)) . '.sqlite';
        self::$rateLimitDir = sys_get_temp_dir() . '/vl_resend_audit_rl_' . bin2hex(random_bytes(8));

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
        foreach (glob(self::$rateLimitDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$rateLimitDir);
    }

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];

        $this->app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->db  = $this->app->getContainer()->get(Connection::class);

        // Rate limiting shares persistent storage between runs; isolate it so
        // repeated test runs do not exhaust the verify-resend budget.
        $this->app->getContainer()->set(RateLimiter::class, new RateLimiter(self::$rateLimitDir));
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function createUnverifiedUser(string $email): int
    {
        $this->db->insert(VL_DB_PREFIX . 'users', [
            'email'             => $email,
            'password'          => password_hash('Curr3nt!pass', PASSWORD_BCRYPT, ['cost' => 4]),
            'name'              => 'Unverified User',
            'email_verified_at' => null,
        ]);
        $id     = (int) $this->db->lastInsertId();
        $roleId = $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'roles WHERE slug = ?', ['subscriber']);
        self::assertNotFalse($roleId);
        $this->db->insert(VL_DB_PREFIX . 'user_roles', ['user_id' => $id, 'role_id' => (int) $roleId]);

        return $id;
    }

    private function login(int $userId): void
    {
        $_SESSION = [
            'user_id'          => $userId,
            'user_role'        => 'subscriber',
            'user_permissions' => [],
            '_csrf_tokens'     => 'audit-token',
        ];
    }

    private function send(string $method, string $path): ResponseInterface
    {
        $request = (new RequestFactory())->createRequest($method, $path)
            ->withHeader('X-CSRF-Token', 'audit-token');

        return $this->app->handle($request);
    }

    public function testGetDoesNotResendVerificationEmail(): void
    {
        $userId = $this->createUnverifiedUser('resend-get@example.com');
        $this->login($userId);

        $response = $this->send('GET', '/account/verify-email/resend');

        self::assertGreaterThanOrEqual(400, $response->getStatusCode(), 'GET must not trigger a verification email.');
        self::assertNull(
            $this->db->fetchOne('SELECT verification_token FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$userId]),
            'GET must not rotate the verification token.',
        );
    }

    public function testPostResendsVerificationEmailWithCsrfToken(): void
    {
        $userId = $this->createUnverifiedUser('resend-post@example.com');
        $this->login($userId);

        $response = $this->send('POST', '/account/verify-email/resend');

        self::assertSame(302, $response->getStatusCode());
        self::assertNotNull(
            $this->db->fetchOne('SELECT verification_token FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$userId]),
        );
    }

    public function testTheProfileFormHoldsNoForeignSubmitButton(): void
    {
        $this->login($this->createUnverifiedUser('resend-form@example.com'));

        $html = (string) $this->send('GET', '/account/profile')->getBody();

        self::assertSame(1, preg_match('#<form[^>]*id="profile-form".*?</form>#s', $html, $form));
        self::assertStringNotContainsString('formaction', $form[0]);
        self::assertStringContainsString('form="resend-verification-form"', $form[0]);
        self::assertMatchesRegularExpression('#<form[^>]*id="resend-verification-form"[^>]*/verify-email/resend"#', $html);
    }
}
