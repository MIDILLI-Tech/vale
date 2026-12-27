<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Payment;

use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shop\Entity\Coupon;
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
     * @return bool true only for the caller that moved the order to a paid status;
     *              false as well for a payment that is kept on hold for review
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
        $couponCounts  = $this->consumeReturnedCoupon($order);
        // The discount was given back and is used up meanwhile: the money has
        // arrived, but the shop decides whether to fulfil or refund the order.
        $status = match (true) {
            !$couponCounts                             => 'on-hold',
            $order->isAllItemsDigital($this->products) => 'completed',
            default                                    => 'processing',
        };

        if ($this->orders instanceof OrderPaymentClaimInterface
            && !$this->orders->claimPayment(
                (int) $order->getId(),
                $status,
                $transactionId,
                PaymentConfirmation::PAYABLE_STATUSES,
            )
        ) {
            $this->undoCouponUse($order, $couponCounts);

            return false;
        }

        $order->setStatus($status);
        $order->setPaidAt(new \DateTimeImmutable());
        if ($transactionId !== '') {
            $order->setTransactionId($transactionId);
        }
        if ($couponCounts && $order->isCouponReturned() === true) {
            $this->orders->resetCouponReturn((int) $order->getId());
            $order->setCouponReturned(false);
        }
        $this->orders->save($order);
        $this->orderLogs?->add((int) $order->getId(), 'payment_received', $logMessage);
        if (!$couponCounts) {
            $this->orderLogs?->add(
                (int) $order->getId(),
                'coupon_limit_exceeded',
                'Payment kept on hold: coupon ' . $order->getCouponCode() . ' of order ' . $order->getOrderNumber()
                    . ' was used up before the payment arrived. Continue the order or refund it.',
                'system',
                null,
                'System',
            );

            return false;
        }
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

    /**
     * A failed attempt gave the coupon use back; the successful retry spends it
     * again. False when the coupon has no use left for this order.
     */
    private function consumeReturnedCoupon(Order $order): bool
    {
        $coupon = $this->returnedCoupon($order);
        if ($coupon === null) {
            return true;
        }

        $email    = (string) ($order->getBilling()['email'] ?? '');
        $perEmail = $coupon->getMaxUsesPerEmail();
        if ($perEmail > 0 && $email !== ''
                          && $this->coupons?->countUsesByEmail($coupon->getCode(), $email) >= $perEmail
        ) {
            return false;
        }

        return $this->coupons?->incrementUsesIfAvailable((int) $coupon->getId()) ?? true;
    }

    private function undoCouponUse(Order $order, bool $consumed): void
    {
        $coupon = $consumed ? $this->returnedCoupon($order) : null;
        if ($coupon !== null) {
            $this->coupons?->decrementUses((int) $coupon->getId());
        }
    }

    private function returnedCoupon(Order $order): ?Coupon
    {
        $code = (string) $order->getCouponCode();

        return $code === '' || $order->isCouponReturned() !== true ? null : $this->coupons?->findByCode($code);
    }
}
