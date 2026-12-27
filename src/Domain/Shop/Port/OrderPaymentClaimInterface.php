<?php

declare(strict_types=1);

namespace ValeApp\Domain\Shop\Port;

/**
 * Atomic order payment transitions. The gateway webhook and the browser return
 * confirm the same payment concurrently; only the caller whose claim succeeds
 * may run the "order paid" side effects.
 */
interface OrderPaymentClaimInterface
{
    /** @param list<string> $payableStatuses statuses the order may be paid from */
    public function claimPayment(int $orderId, string $newStatus, string $transactionId, array $payableStatuses): bool;

    /** Move a still pending order to "failed"; false when it was paid or closed meanwhile. */
    public function claimPaymentFailure(int $orderId): bool;

    /** Change the status only if nobody else changed it since it was read. */
    public function claimStatus(int $orderId, string $from, string $to): bool;
}
