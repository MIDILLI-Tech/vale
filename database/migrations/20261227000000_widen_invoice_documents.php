<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * MySQL's TEXT ends at 64 KB: issuing an invoice with many order lines failed
 * because snapshot and XML did not fit. PostgreSQL and SQLite have no limit.
 */
final class WidenInvoiceDocuments extends AbstractMigration
{
    public function up(): void
    {
        if ($this->getAdapter()->getAdapterType() !== 'mysql') {
            return;
        }

        $p       = $this->getAdapter()->getOption('db_prefix') ?? 'vl_';
        $options = ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true];

        $this->table($p . 'invoices')
            ->changeColumn('snapshot', 'text', $options)
            ->changeColumn('xml', 'text', $options)
            ->update();
        $this->table($p . 'order_logs')->changeColumn('note', 'text', $options)->update();
    }

    public function down(): void
    {
        // Narrowing the columns would cut off issued invoices.
    }
}
