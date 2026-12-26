<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Payment;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Payment\PaymentConfirmation;
use ValeApp\Infrastructure\Payment\PaymentSettlement;
use ValeApp\Infrastructure\Persistence\DbalDownloadRepository;
use ValeApp\Infrastructure\Persistence\DbalOrderRepository;

final class PaymentSettlementTest extends TestCase
{
    private function order(string $status = 'pending', string $currency = 'EUR', float $total = 50.0): Order
    {
        $order = new Order('ORD-1', ['email' => 'buyer@example.com'], null);
        $order->setCurrency($currency);
        $order->setTotal($total);
        $order->setStatus($status);

        return $order;
    }

    public function testOnlyAMatchingPaymentSettlesAnOrder(): void
    {
        $order = $this->order();
        $paid  = ['order_number' => 'ORD-1', 'amount' => 5000, 'currency' => 'EUR'];

        self::assertNull(PaymentConfirmation::mismatch($order, $paid));
        self::assertNotNull(PaymentConfirmation::mismatch($order, ['order_number' => 'ORD-2'] + $paid));
        self::assertNotNull(PaymentConfirmation::mismatch($order, ['amount' => 4999] + $paid));
        self::assertNotNull(PaymentConfirmation::mismatch($order, ['currency' => 'JPY'] + $paid));
        self::assertNotNull(PaymentConfirmation::mismatch($order, ['amount' => 5000]), 'An unlinked payment needs a binding.');
        self::assertNull(PaymentConfirmation::mismatch($order, ['amount' => 5000], true));
    }

    public function testZeroDecimalAmountsAreComparedInWholeUnits(): void
    {
        self::assertNull(PaymentConfirmation::mismatch(
            $this->order('pending', 'JPY', 1500.0),
            ['order_number' => 'ORD-1', 'amount' => 1500, 'currency' => 'JPY'],
        ));
    }

    public function testTwoStaleCopiesOfAnOrderSettleItOnce(): void
    {
        $db = $this->database();
        $db->insert(VL_DB_PREFIX . 'orders', ['id' => 1, 'status' => 'pending']);
        $orders = new DbalOrderRepository($db);

        self::assertTrue($orders->claimPayment(1, 'processing', 'tx-1', PaymentConfirmation::PAYABLE_STATUSES));
        self::assertFalse($orders->claimPayment(1, 'processing', 'tx-1', PaymentConfirmation::PAYABLE_STATUSES));
        self::assertFalse($orders->claimPaymentFailure(1), 'A late failure must not undo the payment.');
    }

    public function testAPaidOrderIsNotSettledAgain(): void
    {
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::never())->method('doAction');

        $settlement = new PaymentSettlement(
            new DbalOrderRepository($this->database()),
            $this->createStub(ProductRepositoryInterface::class),
            $events,
        );

        self::assertFalse($settlement->settle($this->order('processing'), ['order_number' => 'ORD-1'], 'log'));
    }

    public function testADownloadLimitHoldsForParallelRequests(): void
    {
        $db = $this->database();
        $db->insert(VL_DB_PREFIX . 'order_downloads', ['id' => 1, 'download_limit' => 1, 'download_count' => 0]);
        $downloads = new DbalDownloadRepository($db);

        self::assertTrue($downloads->claimDownload(1));
        self::assertFalse($downloads->claimDownload(1));
    }

    private function database(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE ' . VL_DB_PREFIX . 'orders (id INTEGER PRIMARY KEY, status TEXT, transaction_id TEXT, paid_at TEXT, updated_at TEXT)');
        $db->executeStatement('CREATE TABLE ' . VL_DB_PREFIX . 'order_downloads (id INTEGER PRIMARY KEY, download_limit INTEGER, download_count INTEGER)');

        return $db;
    }
}
