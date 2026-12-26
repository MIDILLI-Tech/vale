<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Front;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Repository\WithdrawalRequestRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\RateLimiter;

#[CoversNothing]
final class WithdrawalControllerTest extends TestCase
{
    private const ORDER_NUMBER = 'SHOP-LATEWD-1';
    private const EMAIL        = 'late-withdrawal@example.com';

    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_withdrawal_test_' . bin2hex(random_bytes(8)) . '.sqlite';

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
        $this->enableWithdrawalFunction();
        $this->clearFormRateLimit();
    }

    protected function tearDown(): void
    {
        $this->deleteFixtures();
    }

    public function testADeclarationPastTheRegularPeriodIsFlaggedLate(): void
    {
        $this->createDeliveredOrder(new \DateTimeImmutable('-20 days'));

        $response = $this->postDeclaration();
        $body     = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode(), $body);
        self::assertStringContainsString(
            'Your declaration reached us after the regular withdrawal period.',
            $body,
        );

        $row = self::$db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'withdrawal_requests WHERE order_number = ?',
            [self::ORDER_NUMBER],
        );

        self::assertIsArray($row);
        self::assertSame('pending', $row['status']);
        self::assertSame(0, (int) $row['deadline_estimated']);
        self::assertNotNull($row['deadline_at']);
        self::assertLessThan(new \DateTimeImmutable(), new \DateTimeImmutable((string) $row['deadline_at']));

        /** @var WithdrawalRequestRepositoryInterface $repository */
        $repository = $this->app->getContainer()->get(WithdrawalRequestRepositoryInterface::class);

        $stored = $repository->findByReference((string) $row['reference']);

        self::assertNotNull($stored);
        self::assertTrue($stored->isLate());
        self::assertFalse($stored->isDeadlineEstimated());
    }

    public function testADeclarationAfterTheLongStopIsRecordedInsteadOfRejected(): void
    {
        // Confirmed delivery 13 months ago: the regular period and the CRD
        // Article 10 extension have both run out. The old controller answered
        // this with 422 and dropped the statement.
        $this->createDeliveredOrder(new \DateTimeImmutable('-13 months'));

        $response = $this->postDeclaration();
        $body     = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode(), $body);
        self::assertStringContainsString(
            'Your declaration reached us after the regular withdrawal period.',
            $body,
        );

        $row = self::$db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'withdrawal_requests WHERE order_number = ?',
            [self::ORDER_NUMBER],
        );

        self::assertIsArray($row);
        self::assertSame('pending', $row['status']);
        self::assertNotNull($row['deadline_at']);
    }

    private function postDeclaration(): ResponseInterface
    {
        return $this->post([
            'order_number' => self::ORDER_NUMBER,
            'email'        => self::EMAIL,
            'name'         => 'Ada Lovelace',
            'confirm'      => '1',
        ]);
    }

    /**
     * @param array<string, string> $body
     */
    private function post(array $body): ResponseInterface
    {
        $request = (new RequestFactory())->createRequest('POST', '/withdrawal')
            ->withHeader('X-CSRF-Token', 'test-token')
            ->withParsedBody($body);

        return $this->app->handle($request);
    }

    /** The form limiter persists across runs, so each test starts with a fresh budget. */
    private function clearFormRateLimit(): void
    {
        $request = (new RequestFactory())->createRequest('POST', '/withdrawal');

        /** @var RateLimiter $limiter */
        $limiter = $this->app->getContainer()->get(RateLimiter::class);
        $limiter->clear('form', (string) vl_client_ip($request));
    }

    private function enableWithdrawalFunction(): void
    {
        /** @var DbalSettingsRepository $settings */
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('shop_enabled', '1', 'general');
        $settings->set('compliance_withdrawal_function', '1', 'legal');
        $settings->set('refund_period_days', '14', 'ecommerce');
    }

    private function createDeliveredOrder(\DateTimeImmutable $deliveredAt): void
    {
        self::$db->insert(VL_DB_PREFIX . 'orders', [
            'order_number'        => self::ORDER_NUMBER,
            'order_type'          => 'shop',
            'status'              => 'completed',
            'currency'            => 'EUR',
            'total'               => 25.00,
            'billing'             => json_encode([
                'first_name' => 'Ada',
                'last_name'  => 'Lovelace',
                'email'      => self::EMAIL,
            ]),
            'payment_method'      => 'manual',
            'delivered_at'        => $deliveredAt->format('Y-m-d H:i:s'),
            'delivered_at_source' => Order::DELIVERY_SOURCE_MANUAL,
            'created_at'          => date('Y-m-d H:i:s', strtotime('-30 days')),
        ]);
    }

    private function deleteFixtures(): void
    {
        self::$db->executeStatement(
            'DELETE FROM ' . VL_DB_PREFIX . 'withdrawal_requests WHERE order_number = ?',
            [self::ORDER_NUMBER],
        );
        self::$db->executeStatement(
            'DELETE FROM ' . VL_DB_PREFIX . 'orders WHERE order_number = ?',
            [self::ORDER_NUMBER],
        );
    }

    public function testTheOrderNumberAloneDoesNotRevealTheOrdersDates(): void
    {
        $this->createDeliveredOrder(new \DateTimeImmutable('-5 days'));
        $body = fn (string $query): string => (string) $this->app->handle(
            (new RequestFactory())->createRequest('GET', '/withdrawal?' . $query),
        )->getBody();

        self::assertStringNotContainsString('Withdrawal period for this order', $body('order=' . self::ORDER_NUMBER));
        self::assertStringContainsString(
            'Withdrawal period for this order',
            $body('order=' . self::ORDER_NUMBER . '&email=' . urlencode(self::EMAIL)),
        );
    }

    public function testTheConfirmationQuotesTheConsumersOwnItemsAndTheReceiptTime(): void
    {
        $withdrawal = new \ValeApp\Domain\Shop\Entity\WithdrawalRequest(self::ORDER_NUMBER, self::EMAIL, 'W-1');
        $withdrawal->setItems([
            ['product_name' => 'Candle', 'quantity' => 1, 'variation' => null],
            ['product_name' => 'Lamp', 'quantity' => 1, 'variation' => null],
        ]);
        $withdrawal->setCreatedAt(new \DateTimeImmutable('2026-12-01 09:30:00'));
        $withdrawal->setItemsNote('Only the first one');

        $html = $this->app->getContainer()->get(\Slim\Views\Twig::class)->getEnvironment()->render(
            'mail/withdrawal-confirmation.twig',
            [
                'withdrawal'       => $withdrawal,
                'email_border'     => '#ddd',
                'email_text'       => '#111',
                'email_text_muted' => '#666',
                'email_bg'         => '#fff',
            ],
        );

        self::assertStringContainsString('Only the first one', $html);
        self::assertStringNotContainsString('Lamp', $html);
        self::assertStringContainsString('01 Dec 2026, 09:30', $html);
    }
}
