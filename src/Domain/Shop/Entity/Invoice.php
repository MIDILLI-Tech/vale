<?php

declare(strict_types=1);

namespace ValeApp\Domain\Shop\Entity;

use ValeApp\Domain\Shared\Entity\BaseEntity;

/**
 * An issued invoice document. The snapshot and XML are frozen at issue time:
 * correcting an invoice creates a new row that points at the document it
 * supersedes, so the original never changes.
 */
class Invoice extends BaseEntity
{
    public const STATUS_ISSUED    = 'issued';
    public const STATUS_CORRECTED = 'corrected';
    public const STATUS_CANCELLED = 'cancelled';

    private string $invoiceNumber;
    private string $series     = 'INV';
    private string $status     = self::STATUS_ISSUED;
    private int $orderId;
    private string $orderNumber;
    private int $revision                 = 1;
    private ?int $correctsInvoiceId       = null;
    private string $currency              = 'EUR';
    private float $total                  = 0.0;
    private float $tax                    = 0.0;
    private array $snapshot               = [];
    private ?string $xml                  = null;
    private ?string $pdfPath              = null;
    private ?string $hash                 = null;
    private ?\DateTimeImmutable $issuedAt = null;

    public function __construct(string $invoiceNumber, int $orderId, string $orderNumber)
    {
        $this->invoiceNumber = $invoiceNumber;
        $this->orderId       = $orderId;
        $this->orderNumber   = $orderNumber;
    }

    public static function fromRow(array $row): self
    {
        $invoice = new self(
            (string) $row['invoice_number'],
            (int) $row['order_id'],
            (string) $row['order_number'],
        );

        $invoice->id                = isset($row['id']) ? (int) $row['id'] : null;
        $invoice->series            = (string) ($row['series'] ?? 'INV');
        $invoice->status            = (string) ($row['status'] ?? self::STATUS_ISSUED);
        $invoice->revision          = (int) ($row['revision'] ?? 1);
        $invoice->correctsInvoiceId = isset($row['corrects_invoice_id']) && $row['corrects_invoice_id'] !== null
            ? (int) $row['corrects_invoice_id']
            : null;
        $invoice->currency          = (string) ($row['currency'] ?? 'EUR');
        $invoice->total             = (float) ($row['total'] ?? 0);
        $invoice->tax               = (float) ($row['tax'] ?? 0);
        $invoice->xml               = $row['xml']      ?? null;
        $invoice->pdfPath           = $row['pdf_path'] ?? null;
        $invoice->hash              = $row['hash']     ?? null;

        $snapshot = $row['snapshot'] ?? null;
        if (is_string($snapshot) && $snapshot !== '') {
            $decoded           = json_decode($snapshot, true);
            $invoice->snapshot = is_array($decoded) ? $decoded : [];
        }

        if (!empty($row['issued_at'])) {
            $invoice->issuedAt = new \DateTimeImmutable((string) $row['issued_at']);
        }
        if (!empty($row['created_at'])) {
            $invoice->createdAt = new \DateTimeImmutable((string) $row['created_at']);
        }
        if (!empty($row['updated_at'])) {
            $invoice->updatedAt = new \DateTimeImmutable((string) $row['updated_at']);
        }

        return $invoice;
    }

    public function getInvoiceNumber(): string
    {
        return $this->invoiceNumber;
    }

    /** Re-assigned by the storage layer only when a unique collision forces a retry. */
    public function setInvoiceNumber(string $invoiceNumber): void
    {
        $this->invoiceNumber = $invoiceNumber;
    }

    public function getSeries(): string
    {
        return $this->series;
    }

    public function setSeries(string $series): void
    {
        $this->series = $series;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getOrderId(): int
    {
        return $this->orderId;
    }

    public function getOrderNumber(): string
    {
        return $this->orderNumber;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function setRevision(int $revision): void
    {
        $this->revision = max(1, $revision);
    }

    public function getCorrectsInvoiceId(): ?int
    {
        return $this->correctsInvoiceId;
    }

    public function corrects(int $invoiceId): void
    {
        $this->correctsInvoiceId = $invoiceId;
    }

    public function isCorrection(): bool
    {
        return $this->revision > 1 || $this->correctsInvoiceId !== null;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): void
    {
        $this->currency = strtoupper($currency);
    }

    public function getTotal(): float
    {
        return $this->total;
    }

    public function setTotal(float $total): void
    {
        $this->total = round($total, 2);
    }

    public function getTax(): float
    {
        return $this->tax;
    }

    public function setTax(float $tax): void
    {
        $this->tax = round($tax, 2);
    }

    /** @return array<string, mixed> */
    public function getSnapshot(): array
    {
        return $this->snapshot;
    }

    /** @param array<string, mixed> $snapshot */
    public function setSnapshot(array $snapshot): void
    {
        $this->snapshot = $snapshot;
    }

    public function getXml(): ?string
    {
        return $this->xml;
    }

    public function setXml(?string $xml): void
    {
        $this->xml = $xml;
    }

    public function getPdfPath(): ?string
    {
        return $this->pdfPath;
    }

    public function setPdfPath(?string $pdfPath): void
    {
        $this->pdfPath = $pdfPath;
    }

    public function getHash(): ?string
    {
        return $this->hash;
    }

    public function setHash(?string $hash): void
    {
        $this->hash = $hash;
    }

    public function getIssuedAt(): ?\DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function setIssuedAt(\DateTimeImmutable $issuedAt): void
    {
        $this->issuedAt = $issuedAt;
    }
}
