<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditDeferredAdmin;

use PHPUnit\Framework\Attributes\CoversNothing;
use ValeApp\Application\Shop\OrderStatusEffects;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Tests\Integration\AuditAdminContent\AdminContentTestCase;

#[CoversNothing]
final class CouponRenameTest extends AdminContentTestCase
{
    public function testRenamingACouponCodeKeepsHistoricalOrderRefundsRestorable(): void
    {
        $suffix  = strtoupper(bin2hex(random_bytes(3)));
        $oldCode = 'OLD-' . $suffix;
        $newCode = 'NEW-' . $suffix;

        $this->db->insert(VL_DB_PREFIX . 'coupons', [
            'code'        => $oldCode,
            'type'        => 'percent',
            'amount'      => 10,
            'uses_count'  => 1,
            'max_uses'    => 1,
            'enabled'     => 1,
            'target_type' => 'product',
            'created_at'  => date('Y-m-d H:i:s'),
        ]);
        $couponId = (int) $this->db->lastInsertId();

        $this->db->insert(VL_DB_PREFIX . 'orders', [
            'order_number' => 'ORD-COUPON-' . $suffix,
            'status'       => 'completed',
            'currency'     => 'USD',
            'subtotal'     => 10,
            'total'        => 9,
            'discount'     => 1,
            'coupon_code'  => $oldCode,
            'billing'      => '{}',
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);
        $orderId = (int) $this->db->lastInsertId();

        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $response = $this->send('PUT', '/admin/coupons/' . $couponId, [
            'code'                => $newCode,
            'type'                => 'percent',
            'amount'              => '10',
            'enabled'             => '1',
            'max_uses'            => '1',
            'target_type'         => 'product',
            'membership_duration' => 'once',
            'apply_scope'         => 'all_eligible',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            $newCode,
            $this->db->fetchOne('SELECT code FROM ' . VL_DB_PREFIX . 'coupons WHERE id = ?', [$couponId]),
            'The coupon code itself must be renamed.',
        );

        self::assertSame(
            $newCode,
            $this->db->fetchOne('SELECT coupon_code FROM ' . VL_DB_PREFIX . 'orders WHERE id = ?', [$orderId]),
            'Historical orders must follow the renamed coupon code.',
        );

        $orders  = $this->app->getContainer()->get(OrderRepositoryInterface::class);
        $coupons = $this->app->getContainer()->get(CouponRepositoryInterface::class);
        $order   = $orders->findById($orderId);
        self::assertNotNull($order);

        (new OrderStatusEffects($orders, $coupons))->syncCouponUsage($order, 'completed', 'cancelled');

        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT uses_count FROM ' . VL_DB_PREFIX . 'coupons WHERE id = ?', [$couponId]),
            'Cancelling an order created before the rename must return the coupon use.',
        );
    }
}
