<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Front;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

#[CoversNothing]
final class CancellationControllerTest extends TestCase
{
    private const GATEWAY_ID = 'TEST-SUB-CANCELLATION';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_cancellation_test_' . bin2hex(random_bytes(8)) . '.sqlite';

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
        if (self::$db !== null) {
            try {
                self::$db->close();
            } catch (\Throwable) {
            }
            self::$db = null;
        }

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

        $_SESSION['_csrf_tokens'] = 'test-token';

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;

        if (self::$db === null) {
            self::$db = $app->getContainer()->get(DbalConnection::class);
        }

        $this->deleteFixtures();
        $this->enableButton(true);
    }

    protected function tearDown(): void
    {
        $this->deleteFixtures();
    }

    public function testThePageIsNotReachableWhileTheButtonIsOff(): void
    {
        $this->enableButton(false);

        $response = $this->app->handle((new RequestFactory())->createRequest('GET', '/cancel-contract'));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testThePageRendersTheCancellationForm(): void
    {
        $response = $this->app->handle((new RequestFactory())->createRequest('GET', '/cancel-contract'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Subscription order number', (string) $response->getBody());
    }

    public function testSubmittingCancelsTheSubscriptionAndShowsAConfirmation(): void
    {
        $this->createFixtures();

        $response = $this->post([
            'order_number' => 'SUB-TESTCANCEL',
            'email'        => 'cancel-test@example.com',
        ]);
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Cancellation confirmed', $body);
        self::assertStringContainsString('#SUB-TESTCANCEL', $body);
        self::assertSame('cancelling', $this->subscriptionStatus());
    }

    public function testARepeatedDeclarationStaysHarmless(): void
    {
        $this->createFixtures();

        $this->post(['order_number' => 'SUB-TESTCANCEL', 'email' => 'cancel-test@example.com']);
        $response = $this->post(['order_number' => 'SUB-TESTCANCEL', 'email' => 'cancel-test@example.com']);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('already cancelled', (string) $response->getBody());
        self::assertSame('cancelling', $this->subscriptionStatus());
    }

    public function testAnotherEmailCannotCancelTheSubscription(): void
    {
        $this->createFixtures();

        $response = $this->post([
            'order_number' => 'SUB-TESTCANCEL',
            'email'        => 'someone-else@example.com',
        ]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('active', $this->subscriptionStatus());
    }

    /**
     * @param array<string, string> $body
     */
    private function post(array $body): \Psr\Http\Message\ResponseInterface
    {
        $request = (new RequestFactory())->createRequest('POST', '/cancel-contract')
            ->withHeader('X-CSRF-Token', 'test-token')
            ->withParsedBody($body);

        return $this->app->handle($request);
    }

    private function enableButton(bool $enabled): void
    {
        /** @var DbalSettingsRepository $settings */
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('compliance_cancellation_function', $enabled ? '1' : '0', 'legal');
        $settings->set('subscriptions_enabled', '1', 'general');
    }

    private function createFixtures(): void
    {
        $prefix = VL_DB_PREFIX;

        $userId = (int) self::$db->fetchOne("SELECT id FROM {$prefix}users ORDER BY id LIMIT 1");
        $planId = (int) self::$db->fetchOne("SELECT id FROM {$prefix}membership_plans ORDER BY id LIMIT 1");

        self::assertGreaterThan(0, $userId, 'The seed must provide a user.');
        self::assertGreaterThan(0, $planId, 'The seed must provide a membership plan.');

        self::$db->insert($prefix . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $planId,
            'status'                  => 'active',
            'gateway'                 => 'manual',
            'gateway_subscription_id' => self::GATEWAY_ID,
            'expires_at'              => date('Y-m-d H:i:s', strtotime('+30 days')),
        ]);

        self::$db->insert($prefix . 'orders', [
            'order_number'    => 'SUB-TESTCANCEL',
            'user_id'         => $userId,
            'order_type'      => 'subscription',
            'plan_id'         => $planId,
            'plan_name'       => 'Test Plan',
            'subscription_id' => self::GATEWAY_ID,
            'status'          => 'completed',
            'currency'        => 'EUR',
            'total'           => 9.99,
            'payment_method'  => 'manual',
            'transaction_id'  => 'TEST-TXN-CANCELLATION',
            'billing'         => json_encode(['name' => 'Test Customer', 'email' => 'cancel-test@example.com']),
        ]);
    }

    private function deleteFixtures(): void
    {
        $prefix = VL_DB_PREFIX;

        self::$db->executeStatement("DELETE FROM {$prefix}orders WHERE subscription_id = ?", [self::GATEWAY_ID]);
        self::$db->executeStatement("DELETE FROM {$prefix}user_subscriptions WHERE gateway_subscription_id = ?", [self::GATEWAY_ID]);
    }

    private function subscriptionStatus(): string
    {
        return (string) self::$db->fetchOne(
            'SELECT status FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::GATEWAY_ID],
        );
    }
}
