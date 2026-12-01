<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddPendingPlanChangeToSubscriptions extends AbstractMigration
{
    public function change(): void
    {
        $p = $this->getAdapter()->getOption('db_prefix') ?? 'vl_';

        $this->table($p . 'user_subscriptions')
            ->addColumn('pending_plan_id', 'integer', ['null' => true, 'default' => null, 'signed' => false])
            ->addColumn('pending_plan_effective_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('previous_plan_id', 'integer', ['null' => true, 'default' => null, 'signed' => false])
            ->addColumn('plan_changed_at', 'datetime', ['null' => true, 'default' => null])
            ->update();
    }
}
