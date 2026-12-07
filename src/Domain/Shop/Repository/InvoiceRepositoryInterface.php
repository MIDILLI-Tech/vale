<?php

declare(strict_types=1);

namespace ValeApp\Domain\Shop\Repository;

use ValeApp\Domain\Shop\Entity\Invoice;

interface InvoiceRepositoryInterface
{
    public function findById(int $id): ?Invoice;

    public function findByInvoiceNumber(string $invoiceNumber): ?Invoice;

    /** @return Invoice[] */
    public function findByOrderId(int $orderId): array;

    public function findLatestByOrderId(int $orderId): ?Invoice;

    /**
     * Inserts a new invoice (never updates an issued one) and retries with a
     * fresh number when the UNIQUE index rejects a colliding candidate.
     */
    public function save(Invoice $invoice): Invoice;

    /** Unique number in the given series, e.g. `INV-9F3A1C7E5B2D4A68`. */
    public function nextInvoiceNumber(string $series = 'INV'): string;
}
