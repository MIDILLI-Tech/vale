<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use ValeApp\Domain\Shop\Entity\Invoice;
use ValeApp\Domain\Shop\Repository\InvoiceRepositoryInterface;

final class DbalInvoiceRepository implements InvoiceRepositoryInterface
{
    /** Free-number lookups before giving up on a random candidate. */
    private const NUMBER_ATTEMPTS = 10;

    /** Insert attempts when a concurrent request claimed the number first. */
    private const INSERT_ATTEMPTS = 3;

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    public function findById(int $id): ?Invoice
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'invoices WHERE id = ?',
            [$id],
            [ParameterType::INTEGER],
        );

        return $row === false ? null : Invoice::fromRow($row);
    }

    public function findByInvoiceNumber(string $invoiceNumber): ?Invoice
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'invoices WHERE invoice_number = ?',
            [$invoiceNumber],
            [ParameterType::STRING],
        );

        return $row === false ? null : Invoice::fromRow($row);
    }

    /** @return Invoice[] */
    public function findByOrderId(int $orderId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'invoices WHERE order_id = ? ORDER BY revision ASC, id ASC',
            [$orderId],
            [ParameterType::INTEGER],
        );

        return array_map(static fn (array $row): Invoice => Invoice::fromRow($row), $rows);
    }

    public function findLatestByOrderId(int $orderId): ?Invoice
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'invoices WHERE order_id = ? ORDER BY revision DESC, id DESC LIMIT 1',
            [$orderId],
            [ParameterType::INTEGER],
        );

        return $row === false ? null : Invoice::fromRow($row);
    }

    public function save(Invoice $invoice): Invoice
    {
        if ($invoice->getId() !== null) {
            throw new \LogicException('Issued invoices are immutable; create a new invoice to correct one.');
        }

        $now  = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $data = [
            'invoice_number'      => $invoice->getInvoiceNumber(),
            'series'              => $invoice->getSeries(),
            'status'              => $invoice->getStatus(),
            'order_id'            => $invoice->getOrderId(),
            'order_number'        => $invoice->getOrderNumber(),
            'revision'            => $invoice->getRevision(),
            'corrects_invoice_id' => $invoice->getCorrectsInvoiceId(),
            'currency'            => $invoice->getCurrency(),
            'total'               => $invoice->getTotal(),
            'tax'                 => $invoice->getTax(),
            'snapshot'            => json_encode($invoice->getSnapshot(), JSON_UNESCAPED_SLASHES) ?: null,
            'xml'                 => $invoice->getXml(),
            'pdf_path'            => $invoice->getPdfPath(),
            'hash'                => $invoice->getHash(),
            'issued_at'           => ($invoice->getIssuedAt() ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'created_at'          => $now,
        ];

        for ($attempt = 1;; $attempt++) {
            try {
                $this->db->insert(VL_DB_PREFIX . 'invoices', $data);
                $invoice->setId((int) $this->db->lastInsertId());

                return $invoice;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::INSERT_ATTEMPTS) {
                    throw $e;
                }

                $invoice->setInvoiceNumber($this->nextInvoiceNumber($invoice->getSeries()));

                // The stored XML carries the old number inside its ID element, so
                // dropping it is safer than persisting a document that contradicts
                // the row it is attached to.
                $invoice->setXml(null);
                $invoice->setHash(null);

                $snapshot                   = $invoice->getSnapshot();
                $snapshot['invoice_number'] = $invoice->getInvoiceNumber();
                $invoice->setSnapshot($snapshot);

                $data['invoice_number'] = $invoice->getInvoiceNumber();
                $data['xml']            = null;
                $data['hash']           = null;
                $data['snapshot']       = json_encode($snapshot, JSON_UNESCAPED_SLASHES) ?: null;
            }
        }
    }

    public function nextInvoiceNumber(string $series = 'INV'): string
    {
        $prefix = trim($series) !== '' ? trim($series) : 'INV';

        for ($attempt = 0; $attempt < self::NUMBER_ATTEMPTS; $attempt++) {
            $candidate = $prefix . '-' . strtoupper(bin2hex(random_bytes(8)));
            if (!$this->invoiceNumberExists($candidate)) {
                return $candidate;
            }
        }

        throw new \RuntimeException('Unable to generate a unique invoice number.');
    }

    private function invoiceNumberExists(string $invoiceNumber): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM ' . VL_DB_PREFIX . 'invoices WHERE invoice_number = ?',
            [$invoiceNumber],
            [ParameterType::STRING],
        ) !== false;
    }
}
