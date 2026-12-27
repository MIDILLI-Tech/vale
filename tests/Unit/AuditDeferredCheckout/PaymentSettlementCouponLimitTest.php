<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredCheckout;

use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shop\Entity\Coupon;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Payment\PaymentSettlement;

final class PaymentSettlementCouponLimitTest extends TestCase
{
    private function order(): Order
    {
        $order = new Order('ORD-5', ['email' => 'buyer@example.com']);
        $order->setId(5);
        $order->setStatus('pending');
        $order->setCurrency('EUR');
        $order->setSubtotal(90.0);
        $order->setTotal(90.0);
        $order->setCouponCode('SAVE10');
        $order->setCouponReturned(true);

        return $order;
    }

    public function testReturnedCouponThatReachedItsLimitIsStillCountedAndMarkerCleared(): void
    {
        $coupon = new Coupon('SAVE10', 'percent', 10.0);
        $coupon->setId(9);

        $unconditional = 0;
        $coupons       = $this->createStub(CouponRepositoryInterface::class);
        $coupons->method('findByCode')->willReturn($coupon);
        $coupons->method('incrementUsesIfAvailable')->willReturn(false);
        $coupons->method('incrementUses')->willReturnCallback(static function () use (&$unconditional): void {
            $unconditional++;
        });

        $resets = 0;
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('save')->willReturnArgument(0);
        $orders->method('resetCouponReturn')->willReturnCallback(static function () use (&$resets): void {
            $resets++;
        });

        $logs      = [];
        $orderLogs = $this->createStub(OrderLogRepositoryInterface::class);
        $orderLogs->method('add')->willReturnCallback(
            static function (int $orderId, string $event, ?string $note) use (&$logs): void {
                $logs[] = [$event, $note];
            }
        );

        $settlement = new PaymentSettlement(
            $orders,
            $this->createStub(ProductRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class),
            $coupons,
            $orderLogs,
        );

        $order   = $this->order();
        $settled = $settlement->settle($order, [
            'order_number'   => 'ORD-5',
            'amount'         => 9000,
            'currency'       => 'EUR',
            'transaction_id' => 'tx-1',
        ], 'Payment confirmed.');

        self::assertTrue($settled);
        self::assertSame('completed', $order->getStatus());
        self::assertSame(1, $unconditional, 'A paid order with a returned coupon must still consume one use.');
        self::assertSame(1, $resets, 'The returned marker must be cleared once the paid order is counted.');
        self::assertFalse($order->isCouponReturned());
        self::assertContains('coupon_limit_exceeded', array_column($logs, 0));
    }

    public function testPaidOrderWithDeletedCouponClearsReturnedMarker(): void
    {
        $coupons = $this->createStub(CouponRepositoryInterface::class);
        $coupons->method('findByCode')->willReturn(null);

        $resets = 0;
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('save')->willReturnArgument(0);
        $orders->method('resetCouponReturn')->willReturnCallback(static function () use (&$resets): void {
            $resets++;
        });

        $settlement = new PaymentSettlement(
            $orders,
            $this->createStub(ProductRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class),
            $coupons,
        );

        $order = $this->order();
        self::assertTrue($settlement->settle($order, [
            'order_number'   => 'ORD-5',
            'amount'         => 9000,
            'currency'       => 'EUR',
            'transaction_id' => 'tx-2',
        ], 'Payment confirmed.'));

        self::assertSame(1, $resets);
        self::assertFalse($order->isCouponReturned());
    }
}
