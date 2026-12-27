<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Admin;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;

#[CoversNothing]
final class AutomationControllerTest extends TestCase
{
    private App $app;
    private DbalConnection $db;
    private static string $testDbPath;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vlac_' . bin2hex(random_bytes(8)) . '.sqlite';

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

    /** @return array<string, mixed> */
    private function firstStep(string $sequenceName): array
    {
        $prefix = VL_DB_PREFIX;
        $row    = $this->db->fetchAssociative(
            "SELECT st.* FROM {$prefix}automation_steps st
             INNER JOIN {$prefix}automation_sequences s ON s.id = st.sequence_id WHERE s.name = ?",
            [$sequenceName],
        );
        self::assertIsArray($row, 'No step stored for ' . $sequenceName);

        return $row;
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body = []): void
    {
        $response = $this->app->handle((new RequestFactory())->createRequest('POST', $path)
            ->withHeader('X-CSRF-Token', 'automation-csrf')
            ->withParsedBody($body));

        self::assertSame(302, $response->getStatusCode());
    }

    public function testWeeksAndZeroLimitsAreStoredAndCloned(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'users', ['email' => 'auto@example.com', 'password' => 'unused', 'name' => 'Auto']);
        $_SESSION = [
            'user_id'      => (int) $this->db->lastInsertId(),
            'user_role'    => 'super_admin',
            '_csrf_tokens' => 'automation-csrf',
        ];

        $this->post('/admin/newsletter/automations', [
            'name'         => 'Win back',
            'trigger_type' => 'manual',
            'steps'        => [[
                'delay'                               => '2',
                'delay_unit'                          => 'weeks',
                'subject'                             => 'Hello',
                'body_html'                           => '<p>Hi</p>',
                'min_total_spend_filter'              => '10,50',
                'max_total_spend_filter'              => '0',
                'min_days_since_last_purchase_filter' => '',
                'max_days_since_last_purchase_filter' => '90',
            ]],
        ]);
        $id = (int) $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . "automation_sequences WHERE name = 'Win back'");
        $this->post('/admin/newsletter/automations/' . $id . '/clone');

        foreach (['Win back', 'Win back (Copy)'] as $name) {
            $step = $this->firstStep($name);
            self::assertSame(20160, (int) $step['delay_minutes'], $name);
            self::assertSame(10.5, (float) $step['min_total_spend_filter'], $name);
            self::assertNotNull($step['max_total_spend_filter'], $name);
            self::assertSame(0.0, (float) $step['max_total_spend_filter'], $name);
            self::assertNull($step['min_days_since_last_purchase_filter'], $name);
            self::assertSame(90, (int) $step['max_days_since_last_purchase_filter'], $name);
        }
    }
}
