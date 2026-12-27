<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Payment;

use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Port\OrderPaymentClaimInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;

/**
 * Turns a gateway confirmation into a paid (or failed) order. Shared by the
 * browser return and the webhooks, so both apply the same checks and an order
 * is fulfilled exactly once.
 */
final readonly class PaymentSettlement
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private ProductRepositoryInterface $products,
        private EventDispatcherInterface $events,
        private ?CouponRepositoryInterface $coupons = null,
        private ?OrderLogRepositoryInterface $orderLogs = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payment gateway result, see PaymentConfirmation
     * @return bool true only for the caller that moved the order to a paid status
     */
    public function settle(Order $order, array $payment, string $logMessage, bool $boundToOrder = false): bool
    {
        if (!PaymentConfirmation::isPayable($order)) {
            // Money for an order that was cancelled unpaid needs a manual refund.
            if ($order->getStatus() === 'cancelled' && $order->getPaidAt() === null) {
                $this->orderLogs?->add(
                    (int) $order->getId(),
                    'payment_after_cancellation',
                    'Payment received for a cancelled order. Transaction: '
                        . (string) ($payment['transaction_id'] ?? $payment['payment_id'] ?? 'n/a'),
                );
            }

            return false;
        }

        $mismatch = PaymentConfirmation::mismatch($order, $payment, $boundToOrder);
        if ($mismatch !== null) {
            error_log('[Payment] Order ' . $order->getOrderNumber() . ' not marked as paid: ' . $mismatch . '.');
            $this->orderLogs?->add((int) $order->getId(), 'payment_mismatch', 'Payment rejected: ' . $mismatch . '.');

            return false;
        }

        $transactionId = (string) ($payment['transaction_id'] ?? $payment['payment_id'] ?? '');
        $status        = $order->isAllItemsDigital($this->products) ? 'completed' : 'processing';

        if ($this->orders instanceof OrderPaymentClaimInterface
            && !$this->orders->claimPayment(
                (int) $order->getId(),
                $status,
                $transactionId,
                PaymentConfirmation::PAYABLE_STATUSES,
            )
        ) {
            return false;
        }

        $order->setStatus($status);
        $order->setPaidAt(new \DateTimeImmutable());
        if ($transactionId !== '') {
            $order->setTransactionId($transactionId);
        }
        $this->consumeReturnedCoupon($order);
        $this->orders->save($order);
        $this->orderLogs?->add((int) $order->getId(), 'payment_received', $logMessage);
        $this->events->doAction('order.paid', $order);

        return true;
    }

    /** Mark a still pending order as failed and give its coupon use back. */
    public function fail(Order $order, string $event, string $logMessage): bool
    {
        if ($order->getStatus() !== 'pending') {
            return false;
        }
        if ($this->orders instanceof OrderPaymentClaimInterface
            && !$this->orders->claimPaymentFailure((int) $order->getId())
        ) {
            return false;
        }

        $order->setStatus('failed');
        if (!$this->orders instanceof OrderPaymentClaimInterface) {
            $this->orders->save($order);
        }
        $this->orderLogs?->add((int) $order->getId(), $event, $logMessage);
        $this->returnCoupon($order);

        return true;
    }

    /** The atomic claim keeps this idempotent across cancel, webhook and admin changes. */
    public function returnCoupon(Order $order): void
    {
        $code = (string) $order->getCouponCode();
        if ($code === '' || $this->coupons === null || !$this->orders->claimCouponReturn((int) $order->getId())) {
            return;
        }

        $order->setCouponReturned(true);
        $coupon = $this->coupons->findByCode($code);
        if ($coupon !== null) {
            $this->coupons->decrementUses((int) $coupon->getId());
        }
    }

    /** A failed attempt gave the coupon use back; the successful retry spends it again. */
    private function consumeReturnedCoupon(Order $order): void
    {
        $code = (string) $order->getCouponCode();
        if ($code === '' || $this->coupons === null || $order->isCouponReturned() !== true) {
            return;
        }

        $coupon = $this->coupons->findByCode($code);
        if ($coupon === null) {
            $this->orders->resetCouponReturn((int) $order->getId());
            $order->setCouponReturned(false);

            return;
        }

        if ($this->coupons->incrementUsesIfAvailable((int) $coupon->getId())) {
            $this->orders->resetCouponReturn((int) $order->getId());
            $order->setCouponReturned(false);

            return;
        }

        // The coupon reached its limit while this order's reservation was
        // released. The customer already paid the discounted amount, so count
        // the use honestly, clear the returned marker and record the overrun
        // once instead of leaving a paid order marked as returned.
        $this->coupons->incrementUses((int) $coupon->getId());
        $this->orders->resetCouponReturn((int) $order->getId());
        $order->setCouponReturned(false);
        $this->orderLogs?->add(
            (int) $order->getId(),
            'coupon_limit_exceeded',
            'Coupon ' . $code . ' was reused by paid order ' . $order->getOrderNumber()
                . ' after its limit was reached.',
            'system',
            null,
            'System',
        );
    }
}
