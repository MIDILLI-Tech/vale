<?php

declare(strict_types=1);

namespace ValeApp\Application\Membership;

use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;

/**
 * Writes the "order created" log entry for a membership signup.
 *
 * A free trial charges nothing, so no order row exists for it — the log entry
 * must be skipped instead of being written against a missing order id.
 */
final class SignupOrderLogger
{
    public function __construct(
        private readonly ?OrderLogRepositoryInterface $orderLogs = null,
    ) {
    }

    public function log(?int $orderId, string $message, int $userId, string $username): void
    {
        if ($orderId === null) {
            return;
        }

        $this->orderLogs?->add($orderId, 'order_created', $message, 'system', $userId, $username);
    }
}
