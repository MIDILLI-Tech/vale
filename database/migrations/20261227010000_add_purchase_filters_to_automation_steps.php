<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** The step editor always offered these filters, but there was no column to store them in. */
final class AddPurchaseFiltersToAutomationSteps extends AbstractMigration
{
    public function change(): void
    {
        $p = $this->getAdapter()->getOption('db_prefix') ?? 'vl_';

        $this->table($p . 'automation_steps')
            ->addColumn('min_total_spend_filter', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('max_total_spend_filter', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('min_days_since_last_purchase_filter', 'integer', ['null' => true])
            ->addColumn('max_days_since_last_purchase_filter', 'integer', ['null' => true])
            ->update();
    }
}
