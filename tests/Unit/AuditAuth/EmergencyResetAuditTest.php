<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\EmergencyResetController;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Security\RateLimiter;

final class EmergencyResetAuditTest extends TestCase
{
    private string $rateDir;
    private ?string $previousEnv = null;

    protected function setUp(): void
    {
        $this->rateDir     = sys_get_temp_dir() . '/vl_emg_audit_' . bin2hex(random_bytes(4));
        $this->previousEnv = getenv('EMERGENCY_RESET_TOKEN') ?: null;
        putenv('EMERGENCY_RESET_TOKEN=emergency-test-token');
        $_ENV['EMERGENCY_RESET_TOKEN'] = 'emergency-test-token';
    }

    protected function tearDown(): void
    {
        if ($this->previousEnv === null) {
            putenv('EMERGENCY_RESET_TOKEN');
            unset($_ENV['EMERGENCY_RESET_TOKEN']);
        } else {
            putenv('EMERGENCY_RESET_TOKEN=' . $this->previousEnv);
            $_ENV['EMERGENCY_RESET_TOKEN'] = $this->previousEnv;
        }
        foreach (glob($this->rateDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->rateDir);
    }

    public function testEmergencyResetInvalidatesOutstandingPasswordResetTokens(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement(
            'CREATE TABLE vl_users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NULL, email TEXT NOT NULL, password TEXT NOT NULL,'
            . ' two_factor_enabled INTEGER DEFAULT 0, two_factor_secret TEXT NULL, two_factor_recovery_codes TEXT NULL,'
            . ' session_version INTEGER DEFAULT 0, updated_at TEXT NULL)'
        );
        $db->executeStatement(
            'CREATE TABLE vl_password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, token_hash TEXT NOT NULL,'
            . ' expires_at TEXT NOT NULL, created_at TEXT NULL, used_at TEXT NULL)'
        );
        $db->executeStatement('CREATE TABLE vl_api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL)');
        $db->insert('vl_api_tokens', ['user_id' => 3]);
        $db->insert('vl_users', [
            'id'       => 3,
            'name'     => 'Admin',
            'email'    => 'admin@example.com',
            'password' => 'old-hash',
        ]);
        $db->insert('vl_password_resets', [
            'user_id'    => 3,
            'token_hash' => hash('sha256', 'attacker-pending-token'),
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(static fn ($response, string $template, array $data = []) => $response);

        $controller = new EmergencyResetController(
            $twig,
            $db,
            new RateLimiter($this->rateDir),
            new PasswordHasher(PASSWORD_BCRYPT, 4),
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/admin/emergency-reset/emergency-test-token')
            ->withParsedBody([
                'email'            => 'admin@example.com',
                'password'         => 'StrongPass123!',
                'password_confirm' => 'StrongPass123!',
            ]);

        $response = $controller->reset($request, (new ResponseFactory())->createResponse(), ['token' => 'emergency-test-token']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM vl_password_resets WHERE user_id = 3'));
    }
}
