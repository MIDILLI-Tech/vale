<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\OrderStatusEffects;
use ValeApp\Domain\Shop\Entity\Coupon;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;

final class OrderStatusEffectsAuditTest extends TestCase
{
    public function testCouponIsNotConsumedTwiceWhenOnlyInventoryWasRestored(): void
    {
        $increments = 0;
        $coupon     = new Coupon('SAVE10', 'percent', 10.0);
        $coupon->setId(9);

        $coupons = $this->createStub(CouponRepositoryInterface::class);
        $coupons->method('findByCode')->willReturn($coupon);
        $coupons->method('incrementUsesIfAvailable')->willReturnCallback(static function () use (&$increments): bool {
            $increments++;

            return true;
        });

        $orders = $this->createStub(OrderRepositoryInterface::class);

        $effects = new OrderStatusEffects($orders, $coupons);

        $order = Order::fromRow([
            'id'                  => 5,
            'order_number'        => 'ORD-5',
            'status'              => 'cancelled',
            'currency'            => 'EUR',
            'total'               => '90.00',
            'coupon_code'         => 'SAVE10',
            'inventory_restored'  => 1,
            'coupon_returned'     => 0,
            'billing'             => json_encode(['email' => 'buyer@example.com']),
        ]);

        $effects->syncCouponUsage($order, 'cancelled', 'processing');

        self::assertSame(0, $increments, 'The coupon was never returned, so re-entering paid must not consume it again.');
        self::assertNotTrue($order->isCouponReturned());
    }

    public function testReturnedCouponIsConsumedAgainWhenOrderReentersPaid(): void
    {
        $increments = 0;
        $resets     = 0;
        $coupon     = new Coupon('SAVE10', 'percent', 10.0);
        $coupon->setId(9);

        $coupons = $this->createStub(CouponRepositoryInterface::class);
        $coupons->method('findByCode')->willReturn($coupon);
        $coupons->method('incrementUsesIfAvailable')->willReturnCallback(static function () use (&$increments): bool {
            $increments++;

            return true;
        });

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('resetCouponReturn')->willReturnCallback(static function () use (&$resets): void {
            $resets++;
        });

        $effects = new OrderStatusEffects($orders, $coupons);

        $order = Order::fromRow([
            'id'               => 6,
            'order_number'     => 'ORD-6',
            'status'           => 'cancelled',
            'currency'         => 'EUR',
            'total'            => '90.00',
            'coupon_code'      => 'SAVE10',
            'coupon_returned'  => 1,
            'billing'          => json_encode(['email' => 'buyer@example.com']),
        ]);

        $effects->syncCouponUsage($order, 'cancelled', 'processing');

        self::assertSame(1, $increments);
        self::assertSame(1, $resets);
        self::assertFalse($order->isCouponReturned());
    }
}
