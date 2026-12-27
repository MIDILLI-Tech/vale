<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Uses of limited membership coupons that are reserved while the customer pays. */
final class AddCouponHolds extends AbstractMigration
{
    public function change(): void
    {
        $p = $this->getAdapter()->getOption('db_prefix') ?? 'vl_';

        $this->table($p . 'coupon_holds', ['id' => true, 'signed' => false])
            ->addColumn('coupon_id', 'integer', ['signed' => false])
            ->addColumn('user_id', 'integer', ['signed' => false])
            ->addColumn('expires_at', 'datetime')
            ->addIndex(['coupon_id'], ['name' => 'idx_coupon_holds_coupon'])
            ->addIndex(['expires_at'], ['name' => 'idx_coupon_holds_expires'])
            ->addForeignKey('coupon_id', $p . 'coupons', 'id', ['delete' => 'CASCADE'])
            ->addForeignKey('user_id', $p . 'users', 'id', ['delete' => 'CASCADE'])
            ->create();
    }
}
