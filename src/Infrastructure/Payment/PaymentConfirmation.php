<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Payment;

use ValeApp\Domain\Shop\Entity\Order;

/**
 * Checks that a confirmed gateway payment really belongs to an order and
 * covers it. Gateways report `order_number`, `amount` (minor units) and
 * `currency` when their API returns them.
 */
final class PaymentConfirmation
{
    /** @var list<string> order statuses that may still turn into a paid order */
    public const array PAYABLE_STATUSES = ['pending', 'failed', 'on-hold'];

    /** Currencies PayPal only accepts in whole units although they have two decimals. */
    private const array WHOLE_UNIT_CURRENCIES = ['HUF', 'TWD'];

    public static function isPayable(Order $order): bool
    {
        return in_array($order->getStatus(), self::PAYABLE_STATUSES, true)
            && !($order->getStatus() === 'on-hold' && $order->getPaidAt() !== null);
    }

    /**
     * @param array<string, mixed> $payment
     * @param bool $boundToOrder whether the payment is known to be created for this order
     * @return string|null reason of the mismatch, null when the payment settles the order
     */
    public static function mismatch(Order $order, array $payment, bool $boundToOrder = false): ?string
    {
        $orderNumber = (string) ($payment['order_number'] ?? '');
        if ($orderNumber !== '' && $orderNumber !== $order->getOrderNumber()) {
            return 'payment belongs to another order';
        }
        if ($orderNumber === '' && !$boundToOrder) {
            return 'payment is not linked to this order';
        }

        $orderCurrency = strtoupper($order->getCurrency());
        $currency      = strtoupper((string) ($payment['currency'] ?? ''));
        if ($currency !== '' && $currency !== $orderCurrency) {
            return 'currency ' . $currency . ' does not match ' . $orderCurrency;
        }

        if (isset($payment['amount'])) {
            $expected  = Money::toMinorUnits($order->getTotal(), $orderCurrency);
            $tolerance = in_array($orderCurrency, self::WHOLE_UNIT_CURRENCIES, true) ? 50 : 0;
            if ((int) $payment['amount'] + $tolerance < $expected) {
                return 'amount ' . (int) $payment['amount'] . ' is lower than ' . $expected;
            }
        }

        return null;
    }
}
