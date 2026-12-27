<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use ValeApp\App\Commands\DoctorCommand;

#[CoversNothing]
final class DoctorCommandAuditTest extends TestCase
{
    private string $dbPath;
    private Connection $db;

    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->envBackup = [
            'APP_KEY'     => $_ENV['APP_KEY']     ?? null,
            'APP_URL'     => $_ENV['APP_URL']     ?? null,
            'DB_DRIVER'   => $_ENV['DB_DRIVER']   ?? null,
            'DB_NAME'     => $_ENV['DB_NAME']     ?? null,
            'APP_ENV'     => $_ENV['APP_ENV']     ?? null,
            'ENCRYPT_PII' => $_ENV['ENCRYPT_PII'] ?? null,
        ];

        $this->dbPath = sys_get_temp_dir() . '/vl_doctor_audit_' . bin2hex(random_bytes(6)) . '.sqlite';
        $this->db     = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->dbPath]);
        $p            = VL_DB_PREFIX;
        $this->db->executeStatement("CREATE TABLE {$p}users (id INTEGER PRIMARY KEY, billing_address TEXT, shipping_address TEXT)");
        $this->db->executeStatement("CREATE TABLE {$p}orders (id INTEGER PRIMARY KEY, billing TEXT, shipping_address TEXT)");
        $this->db->executeStatement("CREATE TABLE {$p}migrations (id INTEGER PRIMARY KEY, version TEXT)");
        $this->db->executeStatement("CREATE TABLE {$p}posts (id INTEGER PRIMARY KEY, status TEXT, expires_at TEXT)");
        $this->db->executeStatement("CREATE TABLE {$p}products (id INTEGER PRIMARY KEY, status TEXT, expires_at TEXT, published_at TEXT)");
        $this->db->executeStatement("CREATE TABLE {$p}settings (id INTEGER PRIMARY KEY, `key` TEXT, value TEXT)");

        $this->setEnv('APP_URL', 'https://example.com');
        $this->setEnv('DB_DRIVER', 'sqlite');
        $this->setEnv('DB_NAME', $this->dbPath);
        $this->setEnv('APP_ENV', 'production');
        $this->setEnv('ENCRYPT_PII', '0');
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $this->setEnv($key, (string) $value);
            }
        }
        unset($this->db);
        @unlink($this->dbPath);
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key]    = $value;
        $_SERVER[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function runDoctor(): string
    {
        $tester = new CommandTester(new DoctorCommand($this->db));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    public function testExpiredContentChecksRunOnSqlite(): void
    {
        $past = date('Y-m-d H:i:s', time() - 3600);
        $this->db->insert(VL_DB_PREFIX . 'posts', ['status' => 'published', 'expires_at' => $past]);
        $this->db->insert(VL_DB_PREFIX . 'products', ['status' => 'published', 'expires_at' => $past, 'published_at' => $past]);

        $out = $this->runDoctor();

        self::assertStringContainsString('post(s)/page(s) have expired', $out);
        self::assertStringContainsString('product(s) have expired', $out);
    }

    public function testUppercaseAppKeyIsAcceptedLikeTheApplicationDoes(): void
    {
        $this->setEnv('APP_KEY', strtoupper(bin2hex(random_bytes(32))));

        $out = $this->runDoctor();

        self::assertStringNotContainsString('APP_KEY format invalid', $out);
        self::assertStringContainsString('APP_KEY valid', $out);
    }

    public function testRateLimitDirectoryCheckPointsAtTheRealDirectory(): void
    {
        $out = $this->runDoctor();

        self::assertStringContainsString('storage/cache/ratelimit', $out);
        self::assertStringNotContainsString('storage/ratelimit (missing)', $out);
    }

    public function testUppercaseAppUrlSchemeCountsAsHttps(): void
    {
        $this->setEnv('APP_KEY', bin2hex(random_bytes(32)));
        $this->setEnv('APP_URL', 'HTTPS://example.com');

        $out = $this->runDoctor();

        self::assertStringNotContainsString('APP_URL uses HTTPS (', $out);
        self::assertStringContainsString('APP_URL uses HTTPS', $out);
    }
}
