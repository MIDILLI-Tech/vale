<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Front;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

#[CoversNothing]
final class MembershipPlanChangeControllerTest extends TestCase
{
    private const PAYPAL_ID = 'I-PLANCHANGE-HTTP';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;
    private int $userId                = 0;
    private int $planAId               = 0;
    private int $planBId               = 0;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_plan_change_http_' . bin2hex(random_bytes(8)) . '.sqlite';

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

        /** @var DbalSettingsRepository $settings */
        $settings = $app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('subscriptions_enabled', '1', 'general');

        $this->deleteFixtures();
        $this->createPlans();
        $this->createSubscription();
        $this->createSubscriber();

        $_SESSION['user_id'] = $this->userId;
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user_id']);
        $this->deleteFixtures();
    }

    public function testTheMembershipPageListsTheOtherPlanForPayPal(): void
    {
        $response = $this->get('/membership');
        $body     = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Plan B', $body);
        self::assertStringContainsString('name="plan_id" value="' . $this->planBId . '"', $body);
        self::assertStringContainsString('PayPal', $body, 'The period notice must explain the PayPal approval.');
        self::assertStringNotContainsString('name="plan_id" value="' . $this->planAId . '"', $body);
    }

    public function testPostingAScheduledChangeStoresIt(): void
    {
        $response = $this->post('/membership/change-plan', ['plan_id' => (string) $this->planBId]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->planAId, (int) $this->subscriptionField('plan_id'), 'Billing stays on the old plan.');
        self::assertSame($this->planBId, (int) $this->subscriptionField('pending_plan_id'));
        self::assertNotNull($this->subscriptionField('pending_plan_effective_at'));
    }

    public function testTheScheduledChangeCanBeCancelled(): void
    {
        $this->post('/membership/change-plan', ['plan_id' => (string) $this->planBId]);

        $response = $this->post('/membership/change-plan/cancel', []);

        self::assertSame(302, $response->getStatusCode());
        self::assertNull($this->subscriptionField('pending_plan_id'));
        self::assertNull($this->subscriptionField('pending_plan_effective_at'));
        self::assertSame($this->planAId, (int) $this->subscriptionField('plan_id'), 'Withdrawing must not touch the current plan.');
        self::assertSame('active', (string) $this->subscriptionField('status'));
    }

    public function testAnUnknownPlanIsRejected(): void
    {
        $response = $this->post('/membership/change-plan', ['plan_id' => '99999']);

        self::assertSame(302, $response->getStatusCode());
        self::assertNull($this->subscriptionField('pending_plan_id'));
        self::assertSame($this->planAId, (int) $this->subscriptionField('plan_id'));
    }

    private function createPlans(): void
    {
        $prefix = VL_DB_PREFIX;

        $this->userId = (int) self::$db->fetchOne("SELECT id FROM {$prefix}users ORDER BY id LIMIT 1");
        self::assertGreaterThan(0, $this->userId, 'The seed must provide a user.');

        $this->planAId = (int) self::$db->fetchOne("SELECT id FROM {$prefix}membership_plans ORDER BY id LIMIT 1");
        self::assertGreaterThan(0, $this->planAId, 'The seed must provide a membership plan.');

        self::$db->update(
            $prefix . 'membership_plans',
            ['plan_interval' => 'monthly', 'price' => '9.99', 'tag' => 'plan-a-http', 'trial_days' => 0, 'trial_tag' => null],
            ['id' => $this->planAId],
        );

        self::$db->insert($prefix . 'membership_plans', [
            'name'          => 'Plan B',
            'slug'          => 'plan-b-http',
            'price'         => '19.99',
            'plan_interval' => 'monthly',
            'gateway'       => 'paypal',
            'tag'           => 'plan-b-http',
            'is_active'     => 1,
        ]);
        $this->planBId = (int) self::$db->lastInsertId();
    }

    private function createSubscription(): void
    {
        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $this->userId,
            'plan_id'                 => $this->planAId,
            'gateway'                 => 'paypal',
            'gateway_subscription_id' => self::PAYPAL_ID,
            'status'                  => 'active',
            'expires_at'              => date('Y-m-d H:i:s', strtotime('+20 days')),
            'created_at'              => date('Y-m-d H:i:s'),
            'updated_at'              => date('Y-m-d H:i:s'),
        ]);
    }

    private function createSubscriber(): void
    {
        $prefix = VL_DB_PREFIX;

        if (self::$db->fetchOne("SELECT id FROM {$prefix}newsletter_subscribers WHERE user_id = ?", [$this->userId]) !== false) {
            return;
        }

        self::$db->insert($prefix . 'newsletter_subscribers', [
            'user_id' => $this->userId,
            'email'   => 'plan-change-http@example.com',
            'status'  => 'active',
            'tier'    => 'free',
            'token'   => bin2hex(random_bytes(8)),
        ]);
    }

    private function get(string $path): ResponseInterface
    {
        return $this->app->handle((new RequestFactory())->createRequest('GET', $path));
    }

    /**
     * @param array<string, string> $body
     */
    private function post(string $path, array $body): ResponseInterface
    {
        $request = (new RequestFactory())->createRequest('POST', $path)
            ->withHeader('X-CSRF-Token', 'test-token')
            ->withParsedBody($body);

        return $this->app->handle($request);
    }

    private function subscriptionField(string $column): mixed
    {
        $value = self::$db->fetchOne(
            'SELECT ' . $column . ' FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [self::PAYPAL_ID],
        );

        return $value === false ? null : $value;
    }

    private function deleteFixtures(): void
    {
        $prefix = VL_DB_PREFIX;

        self::$db->executeStatement("DELETE FROM {$prefix}user_subscriptions WHERE gateway_subscription_id = ?", [self::PAYPAL_ID]);
        self::$db->executeStatement("DELETE FROM {$prefix}membership_plans WHERE slug = 'plan-b-http'");
        self::$db->executeStatement("DELETE FROM {$prefix}newsletter_subscribers WHERE email = 'plan-change-http@example.com'");
    }
}
