<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Issued invoices as first-class records: each document keeps its own unique
 * number, the frozen snapshot it was rendered from and the generated
 * EN 16931 XML. Rows are never updated after issue — a correction is a new row
 * that points at the invoice it supersedes.
 */
final class AddInvoices extends AbstractMigration
{
    public function change(): void
    {
        $p = $this->getAdapter()->getOption('db_prefix') ?? 'vl_';

        $this->table($p . 'invoices', ['id' => true, 'signed' => false])
            ->addColumn('invoice_number', 'string', ['limit' => 64])
            ->addColumn('series', 'string', ['limit' => 16, 'default' => 'INV'])
            ->addColumn('status', 'string', ['limit' => 16, 'default' => 'issued'])
            ->addColumn('order_id', 'integer', ['signed' => false])
            ->addColumn('order_number', 'string', ['limit' => 64])
            ->addColumn('revision', 'integer', ['signed' => false, 'default' => 1])
            ->addColumn('corrects_invoice_id', 'integer', ['signed' => false, 'null' => true, 'default' => null])
            ->addColumn('currency', 'string', ['limit' => 3, 'default' => 'EUR'])
            ->addColumn('total', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00'])
            ->addColumn('tax', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00'])
            ->addColumn('snapshot', 'text', ['null' => true])
            ->addColumn('xml', 'text', ['null' => true])
            ->addColumn('pdf_path', 'string', ['limit' => 500, 'null' => true, 'default' => null])
            ->addColumn('hash', 'string', ['limit' => 64, 'null' => true, 'default' => null])
            ->addColumn('issued_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
            ->addIndex(['invoice_number'], ['unique' => true, 'name' => 'idx_invoices_number'])
            ->addIndex(['order_id', 'revision'], ['name' => 'idx_invoices_order'])
            ->addIndex(['status'], ['name' => 'idx_invoices_status'])
            ->create();
    }
}
