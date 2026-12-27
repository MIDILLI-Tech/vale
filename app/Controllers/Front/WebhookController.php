<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Front;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Application\Newsletter\AutomationService;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Port\PaymentGatewayInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Payment\Money;
use ValeApp\Infrastructure\Payment\PaymentConfirmation;
use ValeApp\Infrastructure\Payment\PaymentSettlement;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Persistence\CouponHoldStore;

/**
 * Stripe, PayPal & Mollie webhook endpoints.
 *
 * POST /webhooks/stripe
 * POST /webhooks/paypal
 * POST /webhooks/mollie
 * POST /webhooks/twocheckout
 * POST /webhooks/stripe/subscriptions
 */
final class WebhookController
{
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly ProductRepositoryInterface $products,
        private readonly MailService $mail,
        private readonly EventDispatcherInterface $events,
        private readonly OutboundWebhookService $webhookService,
        /** @var PaymentGatewayInterface[] */
        private readonly array $gateways = [],
        private readonly ?OrderLogRepositoryInterface $orderLogs = null,
        private readonly ?SubscriberRepositoryInterface $subscribers = null,
        private readonly ?AutomationService $automationService = null,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?PlanRepositoryInterface $plans = null,
        private readonly ?CouponRepositoryInterface $coupons = null,
        private readonly ?Connection $db = null,
    ) {
    }

    public function stripe(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, 'stripe', 'Stripe-Signature');
    }

    /**
     * POST /webhooks/stripe/subscriptions
     * Handles subscription-related Stripe events (subscription updated/deleted, invoice paid).
     */
    public function stripeSubscription(Request $request, Response $response): Response
    {
        $payload   = (string) $request->getBody();
        $signature = $request->getHeaderLine('Stripe-Signature');

        $gw = $this->getGateway('stripe');
        if ($gw === null) {
            return $this->json($response, ['error' => 'Gateway not configured'], 503);
        }

        try {
            $event = $gw->handleWebhook($payload, $signature);
            if ($event === null) {
                return $this->json($response, ['ok' => true]);
            }

            $this->processSubscriptionEvent($event);
        } catch (\Throwable $e) {
            error_log('[Stripe Subscription Webhook] ' . $e->getMessage());
            return $this->json($response, ['error' => 'Processing failed'], 500);
        }

        return $this->json($response, ['ok' => true]);
    }

    public function paypal(Request $request, Response $response): Response
    {
        $gw = $this->getGateway('paypal');
        if ($gw === null) {
            return $this->json($response, ['error' => 'Gateway not configured'], 503);
        }

        $payload = (string) $request->getBody();

        // Fail closed: every PayPal webhook must pass PayPal's signature
        // verification API before any event is processed.
        if ($gw instanceof PayPalGateway) {
            $headers = [
                'auth_algo'         => $request->getHeaderLine('Paypal-Auth-Algo'),
                'cert_url'          => $request->getHeaderLine('Paypal-Cert-Url'),
                'transmission_id'   => $request->getHeaderLine('Paypal-Transmission-Id'),
                'transmission_sig'  => $request->getHeaderLine('Paypal-Transmission-Sig'),
                'transmission_time' => $request->getHeaderLine('Paypal-Transmission-Time'),
            ];

            if (!$gw->verifyWebhook($headers, $payload)) {
                error_log('[PayPal Webhook] Signature verification failed — webhook rejected.');
                return $this->json($response, ['ok' => true]);
            }
        }

        try {
            $event = $gw->handleWebhook($payload, $request->getHeaderLine('Paypal-Transmission-Sig'));
            if ($event === null) {
                return $this->json($response, ['ok' => true]);
            }

            $eventType = $event['event'] ?? '';
            if (in_array($eventType, ['subscription_updated', 'subscription_deleted', 'checkout_session_completed', 'invoice_paid', 'invoice_failed'], true)) {
                if ($this->subscriptionService !== null) {
                    $this->processSubscriptionEvent($event);
                }
            } else {
                $this->processEvent($event, 'paypal');
            }
        } catch (\Throwable $e) {
            error_log('[PayPal Webhook] ' . $e->getMessage());
            return $this->json($response, ['error' => 'Processing failed'], 500);
        }

        return $this->json($response, ['ok' => true]);
    }

    public function mollie(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, 'mollie', '');
    }

    public function twocheckout(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, 'twocheckout', '');
    }

    public function checkoutcom(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, 'checkoutcom', 'cko-signature');
    }



    private function handle(Request $request, Response $response, string $gatewayName, string $sigHeader): Response
    {
        $gw = $this->getGateway($gatewayName);
        if ($gw === null) {
            return $this->json($response, ['error' => 'Gateway not configured'], 503);
        }

        $payload   = (string) $request->getBody();
        $signature = $sigHeader !== '' ? $request->getHeaderLine($sigHeader) : '';

        try {
            $event = $gw->handleWebhook($payload, $signature);
            if ($event === null) {
                return $this->json($response, ['ok' => true]); // ignored
            }

            $this->processEvent($event, $gatewayName);
        } catch (\Throwable $e) {
            error_log('[Webhook] ' . $e->getMessage());
            return $this->json($response, ['error' => 'Processing failed'], 500);
        }

        return $this->json($response, ['ok' => true]);
    }

    /**
     * @param array{event:string,subscription_id?:string,subscription_status?:string,customer?:string,amount?:int,invoice_id?:string} $event
     */
    private function processSubscriptionEvent(array $event): void
    {
        if ($this->subscriptionService === null) {
            return;
        }

        $type  = (string) ($event['event'] ?? '');
        $subId = (string) ($event['subscription_id'] ?? '');
        if ($type === 'checkout_session_completed') {
            $subId = (string) ($event['subscription'] ?? '');
            // One-time plans are paid without a Stripe subscription.
            if ($subId === '' && ($event['mode'] ?? '') === 'payment') {
                $subId = SubscriptionService::LIFETIME_PREFIX . (string) ($event['payment_intent'] ?? $event['session_id'] ?? '');
            }
        }

        if ($subId === '') {
            return;
        }

        // checkout.session.completed CREATES the local subscription — it must
        // not require an existing row (that is exactly what this event seeds).
        if ($type === 'checkout_session_completed') {
            if ($this->plans === null || $this->subscribers === null) {
                return;
            }

            if (!in_array($event['payment_status'] ?? '', ['paid', 'no_payment_required'], true)) {
                return;
            }

            $metadata    = $event['metadata'] ?? [];
            $planId      = (int) ($metadata['plan_id'] ?? 0);
            $userId      = (int) ($metadata['user_id'] ?? 0);
            $stripeSubId = $subId;

            if ($planId === 0 || $userId === 0 || $stripeSubId === '') {
                return;
            }

            $existingSub = $this->subscriptionService->findByGatewayId($stripeSubId);
            if ($existingSub !== null) {
                return;
            }

            $plan       = $this->plans->findById($planId);
            $subscriber = $this->subscribers->findByUserId($userId);
            if ($plan === null || $subscriber === null) {
                return;
            }

            $grantedTrial = $metadata['trial_days'] ?? null;
            $plan         = SubscriptionService::withTrialDays($plan, is_numeric($grantedTrial) ? (int) $grantedTrial : null);

            $hasTrial    = $plan->getTrialDays() > 0 && $plan->getInterval() !== 'one_time';
            $trialEndsAt = $hasTrial
                ? new \DateTimeImmutable('+' . $plan->getTrialDays() . ' days')
                : null;

            $this->subscriptionService->createSubscription(
                $userId,
                $plan,
                'stripe',
                $stripeSubId,
                $hasTrial ? 'trialing' : 'active',
                $trialEndsAt,
            );

            if ($hasTrial && $plan->getTrialTag() !== null && $plan->getTrialTag() !== '') {
                $this->subscriptionService->assignTrialTag($subscriber, $plan);
            } else {
                $this->subscriptionService->assignPlanTag($subscriber, $plan);
            }

            $amount          = $event['amount'] ?? 0;
            $currency        = strtoupper((string) ($event['currency'] ?? '')) ?: 'USD';
            $amountFormatted = Money::fromMinorUnits((int) $amount, $currency);

            // Free trials charge nothing — recording a zero-completed order
            // would let the trial sweep flip the membership to active.
            if ((float) $amount > 0) {
                $orderId = $this->subscriptionService->recordPayment(
                    $userId,
                    $plan,
                    'stripe',
                    $stripeSubId,
                    $amountFormatted,
                    $currency,
                    [],
                    'signup:' . $stripeSubId,
                );

                $this->stampCouponFromMetadata($metadata, (int) $orderId, $currency);
            }

            return;
        }

        $subRow = $this->subscriptionService->findByGatewayId($subId);
        if ($subRow === null) {
            return;
        }

        if ($type === 'subscription_updated') {
            $status            = $event['subscription_status']  ?? '';
            $cancelAtPeriodEnd = $event['cancel_at_period_end'] ?? false;
            $localStatus       = (string) $subRow['status'];

            if ($status === 'canceled') {
                if (SubscriptionService::keepsAccessUntilPeriodEnd($subRow)) {
                    return;
                }
                $this->subscriptionService->markCancelled($subId);
            } elseif ($localStatus === 'cancelled'
                || ($localStatus === 'expired' && (!empty($subRow['cancel_at_period_end']) || !empty($subRow['pending_plan_id'])))
                || ($localStatus === 'cancelling' && ($subRow['gateway'] ?? '') === 'paypal')
            ) {
                // Events are not ordered: a late one must not revive a
                // membership that has already ended.
                return;
            } elseif ($cancelAtPeriodEnd && in_array($localStatus, ['active', 'trialing', 'cancelling'], true)) {
                if ($localStatus !== 'cancelling') {
                    $this->subscriptionService->updateSubscriptionStatus($subId, 'cancelling');
                }
            } else {
                $subscriptionStatus = match ($status) {
                    'active'             => 'active',
                    // Keep local trialing state so the trial sweep can act on it.
                    'trialing'           => 'trialing',
                    'past_due'           => 'past_due',
                    'canceled'           => 'cancelled',
                    'incomplete'         => 'incomplete',
                    'incomplete_expired' => 'incomplete_expired',
                    'unpaid'             => 'unpaid',
                    default              => $status,
                };

                $this->subscriptionService->updateSubscriptionStatus($subId, $subscriptionStatus);
            }

            // A trial that converted at the gateway now bills for a new
            // period; roll expires_at forward instead of keeping the trial end.
            if (in_array($status, ['active', 'trialing'], true) && !$cancelAtPeriodEnd) {
                $this->subscriptionService->extendRenewal($subId);
            }

            $planId = (int) ($subRow['plan_id'] ?? 0);
            $userId = (int) ($subRow['user_id'] ?? 0);

            if ($planId > 0 && $userId > 0 && $this->subscribers !== null && $this->plans !== null) {
                $plan       = $this->plans->findById($planId);
                $subscriber = $this->subscribers->findByUserId($userId);

                if ($plan !== null && $subscriber !== null) {
                    if ($status === 'active') {
                        $this->subscriptionService->assignPlanTag($subscriber, $plan);
                    } elseif ($status === 'canceled' || $status === 'incomplete_expired') {
                        $this->subscriptionService->removePlanTag($subscriber, $plan);
                    }
                }
            }
        } elseif ($type === 'subscription_deleted') {
            // The subscription no longer exists at the gateway — terminate
            // locally instead of scheduling another period-end cancellation.
            $this->subscriptionService->markCancelled($subId);

            $planId = (int) ($subRow['plan_id'] ?? 0);
            $userId = (int) ($subRow['user_id'] ?? 0);

            if ($planId > 0 && $userId > 0 && $this->subscribers !== null && $this->plans !== null) {
                $plan       = $this->plans->findById($planId);
                $subscriber = $this->subscribers->findByUserId($userId);

                if ($plan !== null && $subscriber !== null) {
                    $this->subscriptionService->removePlanTag($subscriber, $plan);
                }
            }
        } elseif ($type === 'invoice_failed') {
            // The proration invoice of a plan change could not be collected:
            // put the customer back on the plan they were paying for.
            if ($this->subscriptionService !== null && $subId !== '') {
                $this->subscriptionService->rollbackPlanChange(
                    $subId,
                    strtoupper((string) ($event['currency'] ?? '')),
                    (string) ($event['invoice_id'] ?? ''),
                );
            }
        } elseif ($type === 'invoice_paid') {
            $userId = (int) ($subRow['user_id'] ?? 0);
            $planId = (int) ($subRow['plan_id'] ?? 0);

            if ($planId > 0 && $this->plans !== null) {
                $plan = $this->plans->findById($planId);
                if ($plan !== null) {
                    $amount = (int) ($event['amount'] ?? 0);

                    $reason = (string) ($event['billing_reason'] ?? '');

                    if ($amount < 0) {
                        return;
                    }

                    // A plan change covered by credit is settled with a $0 invoice.
                    if ($amount > 0 || in_array($reason, ['subscription_update', 'subscription_cycle'], true)) {
                        $this->subscriptionService->confirmPlanChange($subId);
                    }

                    if ($amount === 0) {
                        if ($reason === 'subscription_cycle') {
                            // A 100% discounted renewal still rolls the paid
                            // period forward, but records no payment order.
                            $this->subscriptionService->renewAfterCharge($subId);
                        }

                        // A free trial starts with a $0 invoice. Recording it as a
                        // paid renewal would activate the trial early and extend
                        // the membership by a period nobody paid for.
                        return;
                    }

                    $gateway         = $event['gateway'] ?? 'stripe';
                    $currency        = strtoupper((string) ($event['currency'] ?? '')) ?: 'USD';
                    $amountFormatted = Money::fromMinorUnits($amount, $currency);
                    // Stripe supplies an invoice id, PayPal a per-charge id —
                    // either works as the dedup key for this renewal.
                    $reference       = (string) ($event['invoice_id'] ?? ($event['transaction_ref'] ?? ''));
                    // PayPal reports the setup fee like any other charge.
                    if (isset($event['charged_at'])
                        && $this->subscriptionService->isSignupCharge($subId, $amountFormatted, (string) $event['charged_at'])
                    ) {
                        return;
                    }

                    // The first invoice is the signup payment that the checkout
                    // session (webhook or browser return) records as well.
                    $transactionKey  = $reason === 'subscription_create'
                        ? 'signup:' . $subId
                        : ($reference !== '' ? 'charge:' . $reference : null);
                    $isRedelivery = $transactionKey !== null && $this->subscriptionService->isPaymentRecorded($transactionKey);
                    $this->subscriptionService->recordPayment(
                        $userId,
                        $plan,
                        $gateway,
                        $subId,
                        $amountFormatted,
                        $currency,
                        [],
                        $transactionKey,
                    );

                    if (!$isRedelivery && in_array($reason, ['', 'subscription_cycle'], true)) {
                        $this->subscriptionService->renewAfterCharge($subId);
                    } else {
                        $this->subscriptionService->extendRenewal($subId);
                    }
                }
            }
        }
    }

    /** @param array{event: string, order_id?: ?string, status?: string, payment_id?: string} $event */
    private function processEvent(array $event, string $gatewayName): void
    {
        $orderNumber = $event['order_id'] ?? null;
        if ($orderNumber === null) {
            return;
        }

        $order = $this->orders->findByOrderNumber((string) $orderNumber);
        if ($order === null) {
            return;
        }

        $settlement = new PaymentSettlement(
            $this->orders,
            $this->products,
            $this->events,
            $this->coupons,
            $this->orderLogs,
        );

        $status = $event['status'] ?? null;
        if (str_starts_with((string) $order->getSubscriptionId(), SubscriptionService::LIFETIME_PREFIX)) {
            if ($status === 'paid') {
                $this->activateLifetimeMembership($order, $event);
            }

            return;
        }

        if ($status === 'paid') {
            // The signed event names the order it paid for.
            $settled = $settlement->settle(
                $order,
                $event,
                __('Payment confirmed via :gateway. Transaction: :transaction', [
                    ':gateway'     => ucfirst($gatewayName),
                    ':transaction' => (string) ($event['payment_id'] ?? 'n/a'),
                ]),
                true,
            );
            if ($settled) {
                $this->tagSubscriberOrderPaid($order);
            }
        } elseif ($status === 'failed') {
            $settlement->fail(
                $order,
                'payment_failed',
                __('Payment failed reported by :gateway.', [':gateway' => ucfirst($gatewayName)]),
            );
        }
    }

    /** @param array<string, mixed> $event */
    private function activateLifetimeMembership(Order $order, array $event): void
    {
        $mismatch = PaymentConfirmation::mismatch($order, $event, true);
        if ($mismatch !== null) {
            error_log('[Payment] Order ' . $order->getOrderNumber() . ' not marked as paid: ' . $mismatch . '.');
            $this->orderLogs?->add((int) $order->getId(), 'payment_mismatch', 'Payment rejected: ' . $mismatch . '.');

            return;
        }

        $this->subscriptionService?->activateLifetimeOrder((int) $order->getId(), (string) ($event['payment_id'] ?? ''));
    }

    private function getGateway(string $name): ?PaymentGatewayInterface
    {
        foreach ($this->gateways as $gw) {
            if ($gw->getName() === $name) {
                return $gw;
            }
        }
        return null;
    }

    /**
     * Stamp membership coupon metadata onto a recorded subscription order exactly once.
     *
     * @param array<string, mixed> $metadata
     */
    private function stampCouponFromMetadata(array $metadata, int $orderId, string $currency): void
    {
        $couponCode = strtoupper(trim((string) ($metadata['coupon_code'] ?? '')));
        if ($couponCode === '' || $this->coupons === null || $this->db === null) {
            return;
        }

        $discountCents = (int) ($metadata['discount_cents'] ?? 0);
        $discount      = $discountCents > 0 ? (float) Money::fromMinorUnits($discountCents, $currency) : 0.0;

        $stamped = $this->db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'orders SET coupon_code = ?, discount = ?, subtotal = total + ?'
            . " WHERE id = ? AND (coupon_code IS NULL OR coupon_code = '')",
            [$couponCode, $discount, $discount, $orderId],
        );
        if ($stamped === 0) {
            return;
        }

        $cEntity = $this->coupons->findByCode($couponCode);
        if ($cEntity !== null && !$this->coupons->incrementUsesIfAvailable((int) $cEntity->getId())) {
            error_log('[Webhook] Coupon usage limit reached during stamping: ' . $couponCode);
        }
        (new CouponHoldStore($this->db))->release($couponCode, (int) ($metadata['user_id'] ?? 0));
    }

    /** @param array<string, mixed> $data */
    private function json(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($data));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }

    private function tagSubscriberOrderPaid(Order $order): void
    {
        if ($this->subscribers === null) {
            return;
        }
        $email = strtolower(trim($order->getBilling()['email'] ?? ''));
        if ($email === '') {
            return;
        }
        $subscriber = $this->subscribers->findByEmail($email);
        if ($subscriber === null) {
            return;
        }
        $tags    = $subscriber->getTags();
        $changed = false;
        if (!in_array('customer', $tags, true)) {
            $tags[]  = 'customer';
            $changed = true;
        }
        $idx = array_search('pending_order', $tags, true);
        if ($idx !== false) {
            array_splice($tags, $idx, 1);
            $changed = true;
        }
        if ($changed) {
            $subscriber->setTags($tags);
            $this->subscribers->save($subscriber);
            $this->automationService?->enrollSubscriberByTag($subscriber, 'customer');
        }
    }
}
