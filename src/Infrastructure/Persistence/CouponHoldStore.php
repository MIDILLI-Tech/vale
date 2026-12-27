<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use ValeApp\Domain\Shop\Entity\Coupon;

/**
 * Keeps a use of a limited coupon free while the customer pays at the provider.
 * Membership coupons are counted after the payment, so without a hold several
 * checkouts started side by side would all get the last use.
 */
final readonly class CouponHoldStore
{
    /** Lifetime of a Stripe session with a coupon plus time for the webhook. */
    public const int STRIPE_SECONDS = 3600 + 1800;

    /** PayPal approvals expire after three hours. */
    public const int PAYPAL_SECONDS = 3 * 3600 + 900;

    public function __construct(private Connection $db)
    {
    }

    /** @return bool false when every remaining use is taken or held by somebody else */
    public function hold(Coupon $coupon, int $userId, int $seconds): bool
    {
        if ($coupon->getMaxUses() === null) {
            return true;
        }

        $table    = VL_DB_PREFIX . 'coupon_holds';
        $couponId = (int) $coupon->getId();
        $now      = date('Y-m-d H:i:s');
        $until    = date('Y-m-d H:i:s', time() + $seconds);

        $this->db->executeStatement("DELETE FROM {$table} WHERE expires_at <= ?", [$now]);

        // A customer who starts again keeps the place in the queue.
        $own = $this->db->fetchOne(
            "SELECT id FROM {$table} WHERE coupon_id = ? AND user_id = ? ORDER BY id LIMIT 1",
            [$couponId, $userId],
        );
        if ($own !== false) {
            $this->db->update($table, ['expires_at' => $until], ['id' => (int) $own]);

            return true;
        }

        $this->db->insert($table, ['coupon_id' => $couponId, 'user_id' => $userId, 'expires_at' => $until]);
        $id = (int) $this->db->lastInsertId();

        // Counting after the insert decides a tie: the lower id wins.
        $ahead = (int) $this->db->fetchOne(
            "SELECT COUNT(DISTINCT user_id) FROM {$table} WHERE coupon_id = ? AND id < ?",
            [$couponId, $id],
        );
        $uses = (int) $this->db->fetchOne(
            'SELECT uses_count FROM ' . VL_DB_PREFIX . 'coupons WHERE id = ?',
            [$couponId],
        );
        if ($uses + $ahead >= $coupon->getMaxUses()) {
            $this->db->delete($table, ['id' => $id]);

            return false;
        }

        return true;
    }

    /** The use was counted, or the checkout did not start. */
    public function release(string $code, int $userId): void
    {
        $this->db->executeStatement(
            'DELETE FROM ' . VL_DB_PREFIX . 'coupon_holds WHERE user_id = ?'
            . ' AND coupon_id IN (SELECT id FROM ' . VL_DB_PREFIX . 'coupons WHERE code = ?)',
            [$userId, $code],
        );
    }
}
