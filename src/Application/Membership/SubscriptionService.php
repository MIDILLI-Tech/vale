<?php

declare(strict_types=1);

namespace ValeApp\Application\Membership;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use ValeApp\Application\Mail\MailService;
use ValeApp\Domain\Membership\Entity\MembershipPlan;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Infrastructure\Payment\Money;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Payment\StripeGateway;
use ValeApp\Infrastructure\Persistence\CouponHoldStore;

final class SubscriptionService
{
    private const PAYPAL_CANCEL_LEAD_HOURS = 24;

    /** Gateway reference prefix of one-time ("life-time") memberships. */
    public const string LIFETIME_PREFIX = 'LIFETIME-';

    public function __construct(
        private readonly Connection $db,
        private readonly SubscriberRepositoryInterface $subscribers,
        private readonly PlanRepositoryInterface $plans,
        private readonly ?StripeGateway $stripe = null,
        private readonly ?PayPalGateway $paypal = null,
        private readonly ?MailService $mail = null,
    ) {
    }

    public function createSubscription(
        int $userId,
        MembershipPlan $plan,
        string $gateway,
        string $gatewaySubscriptionId,
        string $status = 'active',
        ?\DateTimeImmutable $trialEndsAt = null,
    ): int {
        // The webhook and the browser return both register the same signup.
        $existing = $gatewaySubscriptionId !== '' ? $this->findByGatewayId($gatewaySubscriptionId) : null;
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $now = new \DateTimeImmutable();

        $expiresAt = match (true) {
            $status === 'trialing' && $trialEndsAt   !== null     => $trialEndsAt,
            $status === 'active'   && $trialEndsAt   !== null     => $trialEndsAt,
            $status === 'active'   && $trialEndsAt === null       => $this->calculateExpiresAt($plan, $now),
            default                                               => null,
        };

        $this->db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $plan->getId(),
            'gateway'                 => $gateway,
            'gateway_subscription_id' => $gatewaySubscriptionId,
            'status'                  => $status,
            'trial_ends_at'           => $trialEndsAt?->format('Y-m-d H:i:s'),
            'expires_at'              => $expiresAt?->format('Y-m-d H:i:s'),
            'created_at'              => $now->format('Y-m-d H:i:s'),
            'updated_at'              => $now->format('Y-m-d H:i:s'),
        ]);

        $subscriptionId = (int) $this->db->lastInsertId();

        $this->db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'user_subscriptions SET pending_plan_id = NULL, pending_plan_effective_at = NULL WHERE user_id = ? AND pending_plan_id IS NOT NULL',
            [$userId],
        );

        return $subscriptionId;
    }

    private function calculateExpiresAt(MembershipPlan $plan, \DateTimeImmutable $from): ?\DateTimeImmutable
    {
        return match ($plan->getInterval()) {
            'day', 'daily'       => $from->modify('+1 day'),
            'week', 'weekly'     => $from->modify('+1 week'),
            'month', 'monthly'   => self::addMonths($from, 1),
            'year', 'yearly'     => self::addMonths($from, 12),
            'one_time'           => null,
            default              => null,
        };
    }

    /**
     * Gateways bill a subscription started on the 31st on the last day of
     * shorter months; "+1 month" would overflow into the month after.
     */
    private static function addMonths(\DateTimeImmutable $from, int $months): \DateTimeImmutable
    {
        $target = $from->modify('first day of this month')->modify('+' . $months . ' months');

        return $target->setDate(
            (int) $target->format('Y'),
            (int) $target->format('n'),
            min((int) $from->format('j'), (int) $target->format('t')),
        );
    }

    /**
     * A recurring charge was collected: start the period it pays for.
     *
     * The charge may arrive shortly before the locally stored period end, or
     * after the trial sweep / a failed attempt already took the access away.
     */
    public function renewAfterCharge(string $gatewaySubscriptionId): void
    {
        $row = $this->findByGatewayId($gatewaySubscriptionId);
        if ($row === null) {
            return;
        }

        $status  = (string) $row['status'];
        $revived = $status === 'past_due'
            || ($status === 'expired' && empty($row['cancel_at_period_end']) && empty($row['pending_plan_id']));
        if ($revived) {
            $this->updateSubscriptionStatus($gatewaySubscriptionId, 'active');
        }

        $plan = $this->plans->findById((int) $row['plan_id']);
        if ($plan === null) {
            return;
        }

        $now     = new \DateTimeImmutable();
        $current = !empty($row['expires_at']) ? new \DateTimeImmutable((string) $row['expires_at']) : null;
        $early   = in_array($plan->getInterval(), ['day', 'daily'], true) ? '+12 hours' : '+3 days';
        $isEarly = $current !== null && $current > $now && $current <= $now->modify($early);

        $this->extendRenewal($gatewaySubscriptionId, $isEarly ? $current : null);

        if (!$revived && $status !== 'trialing') {
            return;
        }

        $subscriber = $this->subscribers->findByUserId((int) $row['user_id']);
        if ($subscriber !== null) {
            $this->assignPlanTag($subscriber, $plan);
        }
    }

    /**
     * A successful invoice settles an earlier plan change: a renewal that fails
     * months later must not put the customer back on the old plan.
     */
    public function confirmPlanChange(string $gatewaySubscriptionId): void
    {
        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            ['previous_plan_id' => null, 'plan_changed_at' => null],
            ['gateway_subscription_id' => $gatewaySubscriptionId],
        );
    }

    /**
     * Whether a period-end cancellation still has paid time left. PayPal ends
     * an agreement the moment it is cancelled, so its "cancelled" event must
     * not take away the period the customer already paid for.
     *
     * @param array<string,mixed> $row
     */
    public static function keepsAccessUntilPeriodEnd(array $row): bool
    {
        return ($row['gateway'] ?? '') === 'paypal'
            && ($row['status'] ?? '')  === 'cancelling'
            && !empty($row['cancel_at_period_end'])
            && !empty($row['expires_at'])
            && new \DateTimeImmutable((string) $row['expires_at']) > new \DateTimeImmutable();
    }

    /** Whether the charge is the signup payment that the checkout already recorded. */
    public function isSignupCharge(string $gatewaySubscriptionId, string $amount, string $chargedAt): bool
    {
        $signup = $this->db->fetchAssociative(
            'SELECT total, paid_at FROM ' . VL_DB_PREFIX . "orders WHERE order_type = 'subscription' AND transaction_id = ? LIMIT 1",
            ['signup:' . $gatewaySubscriptionId],
            [ParameterType::STRING],
        );
        if ($signup === false || empty($signup['paid_at']) || abs((float) $signup['total'] - (float) $amount) >= 0.01) {
            return false;
        }

        $charged = strtotime($chargedAt);

        return abs(($charged !== false ? $charged : time()) - (int) strtotime((string) $signup['paid_at'])) < 12 * 3600;
    }

    /**
     * Complete the pending order of a one-time membership and grant access.
     * Safe to call from the webhook and the browser return at the same time.
     */
    public function activateLifetimeOrder(int $orderId, string $transactionId): bool
    {
        $prefix = VL_DB_PREFIX;
        $order  = $this->db->fetchAssociative("SELECT * FROM {$prefix}orders WHERE id = ?", [$orderId]);
        if ($order === false || !str_starts_with((string) $order['subscription_id'], self::LIFETIME_PREFIX)) {
            return false;
        }

        $plan = $this->plans->findById((int) $order['plan_id']);
        if ($plan === null) {
            return false;
        }

        // One transaction: a completed order without the membership it paid for
        // would never be picked up again.
        return (bool) $this->db->transactional(function () use ($prefix, $order, $orderId, $plan, $transactionId): bool {
            $now     = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $claimed = $this->db->executeStatement(
                "UPDATE {$prefix}orders SET status = 'completed', transaction_id = ?, paid_at = ?, updated_at = ?"
                . " WHERE id = ? AND status IN ('pending', 'failed')",
                [$transactionId, $now, $now, $orderId],
            );
            if ($claimed === 0) {
                return false;
            }

            if ((string) ($order['coupon_code'] ?? '') !== '') {
                $this->db->executeStatement("UPDATE {$prefix}orders SET coupon_returned = FALSE WHERE id = ?", [$orderId]);
                $this->db->executeStatement(
                    "UPDATE {$prefix}coupons SET uses_count = uses_count + 1"
                    . ' WHERE code = ? AND (max_uses IS NULL OR uses_count < max_uses)',
                    [(string) $order['coupon_code']],
                );
                (new CouponHoldStore($this->db))->release((string) $order['coupon_code'], (int) $order['user_id']);
            }

            $userId = (int) $order['user_id'];
            $this->createSubscription($userId, $plan, (string) $order['payment_method'], (string) $order['subscription_id']);

            $subscriber = $this->subscribers->findByUserId($userId);
            if ($subscriber !== null) {
                $this->assignPlanTag($subscriber, $plan);
            }

            return true;
        });
    }

    /**
     * Store a one-time membership purchase before the customer is sent to the
     * provider, so the webhook can complete it if the browser never returns.
     * The coupon counts as unused until the payment arrives.
     *
     * @param array<string, mixed> $customerData
     */
    public function createPendingLifetimeOrder(
        int $userId,
        MembershipPlan $plan,
        string $gateway,
        string $orderNumber,
        string $paymentId,
        float $amount,
        string $currency,
        array $customerData,
        string $couponCode = '',
        float $discount = 0.0,
    ): int {
        $orderId = $this->insertSubscriptionOrder(
            $userId,
            $plan,
            $gateway,
            self::LIFETIME_PREFIX . $paymentId,
            $paymentId,
            (string) $amount,
            $currency,
            $customerData,
            null,
            'pending',
            $orderNumber,
        );

        if ($couponCode !== '') {
            $this->db->executeStatement(
                'UPDATE ' . VL_DB_PREFIX . 'orders SET coupon_code = ?, discount = ?, subtotal = total + ?, coupon_returned = TRUE WHERE id = ?',
                [$couponCode, $discount, $discount, $orderId],
            );
        }

        return $orderId;
    }

    /** The plan as this customer can buy it: a trial is granted once per account. */
    public function planForUser(MembershipPlan $plan, int $userId): MembershipPlan
    {
        return $plan->getTrialDays() > 0 && $this->hasUsedTrial($userId) ? self::withTrialDays($plan, 0) : $plan;
    }

    /** @param int|null $days days agreed at checkout, null when they were not stored */
    public static function withTrialDays(MembershipPlan $plan, ?int $days): MembershipPlan
    {
        if ($days === null || $days === $plan->getTrialDays()) {
            return $plan;
        }

        $copy = clone $plan;
        $copy->setTrialDays($days);

        return $copy;
    }

    private function hasUsedTrial(int $userId): bool
    {
        $prefix = VL_DB_PREFIX;

        return $this->db->fetchOne(
            "SELECT 1 FROM {$prefix}user_subscriptions WHERE user_id = ? AND trial_ends_at IS NOT NULL LIMIT 1",
            [$userId],
        ) !== false || $this->db->fetchOne(
            "SELECT 1 FROM {$prefix}orders WHERE user_id = ? AND order_type = 'subscription' AND transaction_id LIKE 'trial:%' LIMIT 1",
            [$userId],
        ) !== false;
    }

    /** Whether a payment with this reference was recorded already. */
    public function isPaymentRecorded(string $transactionReference): bool
    {
        return $this->db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . "orders WHERE order_type = 'subscription' AND transaction_id = ? LIMIT 1",
            [$transactionReference],
            [ParameterType::STRING],
        ) !== false;
    }

    /**
     * Move a recurring subscription to its next billing period.
     *
     * A trialing subscription stores the trial end in expires_at, so a trial
     * that converts to a paid period must roll that date forward — otherwise
     * the customer keeps seeing the trial end as if the membership ended.
     * Calls made while the paid period is still running do nothing.
     */
    public function extendRenewal(string $gatewaySubscriptionId, ?\DateTimeImmutable $periodStart = null): void
    {
        $row = $this->db->fetchAssociative(
            'SELECT id, plan_id, status, expires_at FROM ' . VL_DB_PREFIX . 'user_subscriptions'
            . ' WHERE gateway_subscription_id = ? ORDER BY id DESC LIMIT 1',
            [$gatewaySubscriptionId],
            [ParameterType::STRING],
        );
        if ($row === false) {
            return;
        }
        if (!in_array((string) $row['status'], ['active', 'trialing', 'cancelling'], true)) {
            return;
        }

        $plan = $this->plans->findById((int) $row['plan_id']);
        if ($plan === null) {
            return;
        }

        $now     = new \DateTimeImmutable();
        $current = !empty($row['expires_at']) ? new \DateTimeImmutable((string) $row['expires_at']) : null;

        if ($periodStart === null) {
            if ($current !== null && $current > $now) {
                return;
            }
            $periodStart = $now;
        } else {
            if ($current !== null && $current > $periodStart) {
                $periodStart = $current;
            }
            if ($periodStart < $now) {
                $periodStart = $now;
            }
        }

        $expiresAt = $this->calculateExpiresAt($plan, $periodStart);
        if ($expiresAt === null) {
            return;
        }

        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'status'     => (string) $row['status'] === 'cancelling' ? 'cancelling' : 'active',
                'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ],
            ['id' => (int) $row['id']],
        );
    }

    public function assignPlanTag(Subscriber $subscriber, MembershipPlan $plan, bool $removeTrialTag = true): void
    {
        $tags    = $subscriber->getTags();
        $changed = false;

        $planTag = $plan->getTag();
        if ($planTag !== '' && !in_array($planTag, $tags, true)) {
            $tags[]  = $planTag;
            $changed = true;
        }

        if ($removeTrialTag) {
            $trialTag = $plan->getTrialTag();
            if ($trialTag !== null && $trialTag !== '') {
                $idx = array_search($trialTag, $tags, true);
                if ($idx !== false) {
                    array_splice($tags, $idx, 1);
                    $changed = true;
                }
            }
        }

        if ($changed) {
            $subscriber->setTags($tags);
            $this->subscribers->save($subscriber);
        }
    }

    public function assignTrialTag(Subscriber $subscriber, MembershipPlan $plan): void
    {
        $trialTag = $plan->getTrialTag();
        if ($trialTag === null || $trialTag === '') {
            return;
        }

        $tags = $subscriber->getTags();
        if (!in_array($trialTag, $tags, true)) {
            $tags[] = $trialTag;
            $subscriber->setTags($tags);
            $this->subscribers->save($subscriber);
        }
    }

    public function removePlanTag(Subscriber $subscriber, MembershipPlan $plan): void
    {
        $tags    = $subscriber->getTags();
        $changed = false;

        $planTag = $plan->getTag();
        if ($planTag !== '') {
            $idx = array_search($planTag, $tags, true);
            if ($idx !== false) {
                array_splice($tags, $idx, 1);
                $changed = true;
            }
        }

        $trialTag = $plan->getTrialTag();
        if ($trialTag !== null && $trialTag !== '') {
            $idx = array_search($trialTag, $tags, true);
            if ($idx !== false) {
                array_splice($tags, $idx, 1);
                $changed = true;
            }
        }

        if ($changed) {
            $subscriber->setTags($tags);
            $this->subscribers->save($subscriber);
        }
    }

    public function processExpiredTrials(): int
    {
        $prefix = VL_DB_PREFIX;
        $rows   = $this->db->fetchAllAssociative(
            "SELECT us.*, p.tag AS plan_tag, p.trial_tag AS plan_trial_tag
             FROM {$prefix}user_subscriptions us
             JOIN {$prefix}membership_plans p ON p.id = us.plan_id
             WHERE us.status = 'trialing'
               AND us.trial_ends_at IS NOT NULL
               AND us.trial_ends_at <= ?",
            [(new \DateTimeImmutable())->format('Y-m-d H:i:s')],
            [ParameterType::STRING]
        );

        $count = 0;
        foreach ($rows as $row) {
            $subscriptionId = (int) $row['id'];
            $userId         = (int) $row['user_id'];
            $planId         = (int) $row['plan_id'];

            $plan       = $this->plans->findById($planId);
            $subscriber = $this->subscribers->findByUserId($userId);

            if ($plan === null || $subscriber === null) {
                continue;
            }

            $payment = $this->db->fetchOne(
                "SELECT id FROM {$prefix}orders
                 WHERE subscription_id = ? AND order_type = 'subscription' AND status = 'completed'
                   AND paid_at IS NOT NULL
                 LIMIT 1",
                [$row['gateway_subscription_id']],
                [ParameterType::STRING],
            );

            if ($payment !== false) {
                $this->db->update(
                    $prefix . 'user_subscriptions',
                    [
                        'status'     => 'active',
                        'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                    ],
                    ['id' => $subscriptionId],
                );

                $this->extendRenewal(
                    (string) $row['gateway_subscription_id'],
                    !empty($row['trial_ends_at']) ? new \DateTimeImmutable((string) $row['trial_ends_at']) : null,
                );

                $this->assignPlanTag($subscriber, $plan);
            } else {
                $this->db->update(
                    $prefix . 'user_subscriptions',
                    [
                        'status'     => 'expired',
                        'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                    ],
                    ['id' => $subscriptionId],
                );
                $this->removePlanTag($subscriber, $plan);
            }

            $count++;
        }

        return $count;
    }

    public function removePlanTagBySubscriptionId(string $gatewaySubscriptionId): void
    {
        $subRow = $this->findByGatewayId($gatewaySubscriptionId);
        if ($subRow === null) {
            return;
        }

        $planId = (int) ($subRow['plan_id'] ?? 0);
        $userId = (int) ($subRow['user_id'] ?? 0);
        if ($planId <= 0 || $userId <= 0) {
            return;
        }

        $plan       = $this->plans->findById($planId);
        $subscriber = $this->subscribers->findByUserId($userId);
        if ($plan === null || $subscriber === null) {
            return;
        }

        $this->removePlanTag($subscriber, $plan);
    }

    public function updateSubscriptionStatus(string $gatewaySubscriptionId, string $status): void
    {
        $data = [
            'status'     => $status,
            'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];

        if (in_array($status, ['cancelled', 'expired'], true)) {
            $data['pending_plan_id']           = null;
            $data['pending_plan_effective_at'] = null;
            $data['previous_plan_id']          = null;
            $data['plan_changed_at']           = null;
        }
        if (in_array($status, ['active', 'cancelling'], true)) {
            $data['cancel_at_period_end'] = $status === 'cancelling' ? 1 : 0;
        }

        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            $data,
            ['gateway_subscription_id' => $gatewaySubscriptionId],
        );
    }

    /**
     * Record a membership payment row. Idempotent: when a transaction
     * reference is provided (e.g. an invoice id), duplicate calls for the
     * same charge return the existing order id instead of inserting again.
     *
     * @param array<string, mixed> $customerData
     */
    public function recordPayment(int $userId, MembershipPlan $plan, string $gateway, string $gatewaySubscriptionId, string $amount, string $currency = 'USD', array $customerData = [], ?string $transactionReference = null): int
    {
        $transactionId = $transactionReference ?? $gatewaySubscriptionId;

        $existing = $this->db->fetchOne(
            "SELECT id FROM " . VL_DB_PREFIX . "orders WHERE order_type = 'subscription' AND transaction_id = ? LIMIT 1",
            [$transactionId],
            [ParameterType::STRING],
        );
        if ($existing !== false) {
            return (int) $existing;
        }

        return $this->insertSubscriptionOrder(
            $userId,
            $plan,
            $gateway,
            $gatewaySubscriptionId,
            $transactionId,
            $amount,
            $currency,
            $customerData,
            new \DateTimeImmutable(),
        );
    }

    /**
     * Record the zero-amount order that marks the start of a free trial.
     *
     * `paid_at` stays NULL: processExpiredTrials() converts a trialing
     * subscription to "active" only when a paid order exists, and a trial that
     * was never charged must expire instead.
     *
     * @param array<string, mixed> $customerData
     */
    public function recordTrialStart(int $userId, MembershipPlan $plan, string $gateway, string $gatewaySubscriptionId, string $currency = 'USD', array $customerData = []): int
    {
        $transactionId = 'trial:' . $gatewaySubscriptionId;

        $existing = $this->db->fetchOne(
            "SELECT id FROM " . VL_DB_PREFIX . "orders WHERE order_type = 'subscription' AND transaction_id = ? LIMIT 1",
            [$transactionId],
            [ParameterType::STRING],
        );
        if ($existing !== false) {
            return (int) $existing;
        }

        return $this->insertSubscriptionOrder(
            $userId,
            $plan,
            $gateway,
            $gatewaySubscriptionId,
            $transactionId,
            '0.00',
            $currency,
            $customerData,
            null,
        );
    }

    /** @param array<string, mixed> $customerData */
    private function insertSubscriptionOrder(
        int $userId,
        MembershipPlan $plan,
        string $gateway,
        string $gatewaySubscriptionId,
        string $transactionId,
        string $amount,
        string $currency,
        array $customerData,
        ?\DateTimeImmutable $paidAt,
        string $status = 'completed',
        ?string $orderNumber = null,
    ): int {
        $now = new \DateTimeImmutable();

        // Webhook calls carry no customer data, but the public cancellation
        // page matches the order by the email address stored with it.
        if (empty($customerData['email'])) {
            $user = $this->db->fetchAssociative(
                'SELECT name, email FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
                [$userId],
                [ParameterType::INTEGER],
            );
            $customerData = $user !== false ? $user : $customerData;
        }

        $billing = [
            'name'  => $customerData['name']  ?? '',
            'email' => $customerData['email'] ?? '',
        ];
        if (!empty($customerData['name'])) {
            $parts                 = explode(' ', (string) $customerData['name'], 2);
            $billing['first_name'] = $parts[0] ?? '';
            $billing['last_name']  = $parts[1] ?? '';
        }

        $this->db->insert(VL_DB_PREFIX . 'orders', [
            'order_number'     => $orderNumber ?? 'SUB-' . strtoupper(bin2hex(random_bytes(8))),
            'user_id'          => $userId,
            'order_type'       => 'subscription',
            'plan_id'          => $plan->getId(),
            'plan_name'        => $plan->getName(),
            'subscription_id'  => $gatewaySubscriptionId,
            'status'           => $status,
            'currency'         => $currency,
            'subtotal'         => (float) $amount,
            'total'            => (float) $amount,
            'payment_method'   => $gateway,
            'transaction_id'   => $transactionId,
            'paid_at'          => $paidAt?->format('Y-m-d H:i:s'),
            'billing'          => json_encode($billing),
            'created_at'       => $now->format('Y-m-d H:i:s'),
            'updated_at'       => $now->format('Y-m-d H:i:s'),
        ]);

        $orderId = (int) $this->db->lastInsertId();

        $this->db->insert(VL_DB_PREFIX . 'order_items', [
            'order_id' => $orderId,
            'name'     => $plan->getName(),
            'price'    => (float) $amount,
            'quantity' => 1,
            'subtotal' => (float) $amount,
            'total'    => (float) $amount,
        ]);

        return $orderId;
    }

    public function cancelSubscription(string $gatewaySubscriptionId): void
    {
        $now = new \DateTimeImmutable();
        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'status'                    => 'cancelling',
                'cancel_at_period_end'      => 1,
                'cancelled_at'              => $now->format('Y-m-d H:i:s'),
                'pending_plan_id'           => null,
                'pending_plan_effective_at' => null,
                'previous_plan_id'          => null,
                'plan_changed_at'           => null,
                'updated_at'                => $now->format('Y-m-d H:i:s'),
            ],
            ['gateway_subscription_id' => $gatewaySubscriptionId],
        );

        $this->setOrderStatus($gatewaySubscriptionId, 'cancelled');
    }

    public function markCancelled(string $gatewaySubscriptionId): void
    {
        $now = new \DateTimeImmutable();
        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'status'                    => 'cancelled',
                'cancel_at_period_end'      => 0,
                'pending_plan_id'           => null,
                'pending_plan_effective_at' => null,
                'previous_plan_id'          => null,
                'plan_changed_at'           => null,
                'updated_at'                => $now->format('Y-m-d H:i:s'),
            ],
            ['gateway_subscription_id' => $gatewaySubscriptionId],
        );

        $this->setOrderStatus($gatewaySubscriptionId, 'cancelled');
    }

    public function reactivateSubscription(string $gatewaySubscriptionId): void
    {
        $now = new \DateTimeImmutable();
        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'status'               => 'active',
                'cancel_at_period_end' => 0,
                'updated_at'           => $now->format('Y-m-d H:i:s'),
            ],
            ['gateway_subscription_id' => $gatewaySubscriptionId],
        );
    }

    /**
     * Plans the subscription can switch to right now. Empty when the
     * subscription cannot change plan (not Stripe, scheduled for cancellation,
     * or no alternative recurring plan exists).
     *
     * @param array<string,mixed>|null $row
     * @return MembershipPlan[]
     */
    public function changePlanOptions(?array $row): array
    {
        if ($row === null) {
            return [];
        }

        if (!in_array((string) ($row['status'] ?? ''), ['active', 'trialing'], true)) {
            return [];
        }

        if (!in_array((string) ($row['gateway'] ?? ''), ['stripe', 'paypal'], true)) {
            return [];
        }

        $currentPlanId = (int) ($row['plan_id'] ?? 0);
        $options       = [];

        foreach ($this->plans->findAllActive() as $plan) {
            if ($plan->getId() === $currentPlanId || $plan->getInterval() === 'one_time') {
                continue;
            }

            if ((float) $plan->getPrice() <= 0) {
                continue;
            }
            $options[] = $plan;
        }

        return $options;
    }

    /**
     * Switch a running Stripe subscription to another recurring plan.
     *
     * Stripe charges the prorated difference at once and refuses the change when
     * the payment fails, so the better plan is never handed out unpaid.
     */
    public function changePlan(int $userId, MembershipPlan $newPlan, int $amountCents, string $currency): void
    {
        $row = $this->findActiveByUserId($userId);
        if ($row === null) {
            throw new \RuntimeException('No active subscription found.');
        }

        if ((string) ($row['gateway'] ?? '') !== 'stripe' || $this->stripe === null) {
            throw new \RuntimeException('Plan changes are only available for Stripe subscriptions.');
        }

        if (!in_array((string) ($row['status'] ?? ''), ['active', 'trialing'], true)) {
            throw new \RuntimeException('This subscription can no longer change its plan.');
        }

        $currentPlan = $this->plans->findById((int) ($row['plan_id'] ?? 0));
        if ($currentPlan === null) {
            throw new \RuntimeException('The current plan could not be loaded.');
        }

        if ($currentPlan->getId() === $newPlan->getId()) {
            throw new \RuntimeException('This is already your current plan.');
        }

        if ($newPlan->getInterval() === 'one_time') {
            throw new \RuntimeException('One-time plans cannot be selected as a plan change.');
        }

        if ($amountCents <= 0) {
            throw new \RuntimeException('Free plans cannot be selected as a plan change.');
        }

        $isTrialing = (string) ($row['status'] ?? '') === 'trialing';
        // A plan without a trial must start billing now: keep the old trial and
        // the customer would keep free access on a paid plan until it ended.
        $endTrialNow = $isTrialing && $newPlan->getTrialDays() <= 0;

        $this->stripe->changeSubscriptionPlan(
            (string) $row['gateway_subscription_id'],
            $amountCents,
            strtoupper($currency),
            $newPlan->getInterval(),
            $newPlan->getName(),
            $endTrialNow,
            'always_invoice',
        );

        $now  = new \DateTimeImmutable();
        $data = [
            'plan_id'          => $newPlan->getId(),
            'previous_plan_id' => $currentPlan->getId(),
            'plan_changed_at'  => $now->format('Y-m-d H:i:s'),
            'updated_at'       => $now->format('Y-m-d H:i:s'),
        ];

        if ($endTrialNow) {
            $data['status']        = 'active';
            $data['trial_ends_at'] = null;
            $data['expires_at']    = $this->calculateExpiresAt($newPlan, $now)?->format('Y-m-d H:i:s');
        }

        $this->db->update(VL_DB_PREFIX . 'user_subscriptions', $data, ['id' => (int) $row['id']]);

        $subscriber = $this->subscribers->findByUserId($userId);
        if ($subscriber === null) {
            return;
        }

        $this->removePlanTag($subscriber, $currentPlan);

        if ($isTrialing && !$endTrialNow) {
            $this->assignTrialTag($subscriber, $newPlan);
        } else {
            $this->assignPlanTag($subscriber, $newPlan);
        }
    }

    /**
     * Switch plans: Stripe applies it now with proration, PayPal schedules it
     * for the end of the current period (the agreement cannot change amount).
     *
     * @return 'changed'|'scheduled'
     */
    public function requestPlanChange(int $userId, MembershipPlan $newPlan, int $amountCents, string $currency): string
    {
        $row = $this->findActiveByUserId($userId);
        if ($row === null) {
            throw new \RuntimeException('No active subscription found.');
        }

        $gateway = (string) ($row['gateway'] ?? '');

        if ($gateway === 'stripe') {
            $this->changePlan($userId, $newPlan, $amountCents, $currency);

            return 'changed';
        }

        if ($gateway !== 'paypal') {
            throw new \RuntimeException('This subscription cannot change its plan.');
        }

        $this->schedulePlanChange($row, $newPlan);

        return 'scheduled';
    }

    /**
     * @param array<string,mixed> $row
     */
    private function schedulePlanChange(array $row, MembershipPlan $newPlan): void
    {
        if (!in_array((string) ($row['status'] ?? ''), ['active', 'trialing'], true)) {
            throw new \RuntimeException('This subscription can no longer change its plan.');
        }

        $currentPlan = $this->plans->findById((int) ($row['plan_id'] ?? 0));
        if ($currentPlan !== null && $currentPlan->getId() === $newPlan->getId()) {
            throw new \RuntimeException('This is already your current plan.');
        }

        if ($newPlan->getInterval() === 'one_time') {
            throw new \RuntimeException('One-time plans cannot be selected as a plan change.');
        }

        if ((float) $newPlan->getPrice() <= 0) {
            throw new \RuntimeException('Free plans cannot be selected as a plan change.');
        }

        $effectiveAt = $this->planChangeEffectiveAt($row);
        if ($effectiveAt === null) {
            throw new \RuntimeException('This subscription has no upcoming renewal to move the change to.');
        }

        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'pending_plan_id'           => $newPlan->getId(),
                'pending_plan_effective_at' => $effectiveAt->format('Y-m-d H:i:s'),
                'updated_at'                => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
            ['id' => (int) $row['id']],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    private function planChangeEffectiveAt(array $row): ?\DateTimeImmutable
    {
        $now = new \DateTimeImmutable();

        foreach (['trial_ends_at', 'expires_at'] as $column) {
            $raw = $row[$column] ?? null;
            if (!is_string($raw) || $raw === '') {
                continue;
            }

            try {
                $date = new \DateTimeImmutable($raw);
            } catch (\Throwable) {
                continue;
            }

            if ($date > $now) {
                return $date;
            }
        }

        return null;
    }

    public function cancelScheduledPlanChange(int $userId): bool
    {
        $affected = $this->db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'user_subscriptions SET pending_plan_id = NULL, pending_plan_effective_at = NULL, updated_at = ?'
            . ' WHERE user_id = ? AND pending_plan_id IS NOT NULL',
            [(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $userId],
        );

        return $affected > 0;
    }

    public function findPendingPlanByUserId(int $userId): ?MembershipPlan
    {
        $planId = $this->db->fetchOne(
            'SELECT pending_plan_id FROM ' . VL_DB_PREFIX . 'user_subscriptions'
            . ' WHERE user_id = ? AND pending_plan_id IS NOT NULL ORDER BY id DESC LIMIT 1',
            [$userId],
        );

        return $planId === false ? null : $this->plans->findById((int) $planId);
    }

    /**
     * Applies scheduled plan changes whose period has ended. PayPal agreements
     * cannot change their amount, so the old agreement is closed and the
     * customer has to approve the new plan through checkout.
     */
    public function processScheduledPlanChanges(): int
    {
        $now     = new \DateTimeImmutable();
        $nowSql  = $now->format('Y-m-d H:i:s');
        $applied = 0;

        // 1. Due rows: close the old agreement and end access.
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions'
            . ' WHERE pending_plan_id IS NOT NULL AND pending_plan_effective_at IS NOT NULL'
            . ' AND pending_plan_effective_at <= ? AND status IN (?, ?)',
            [$nowSql, 'active', 'trialing'],
        );

        foreach ($rows as $row) {
            $newPlan   = $this->plans->findById((int) $row['pending_plan_id']);
            $gatewayId = (string) ($row['gateway_subscription_id'] ?? '');

            if ($newPlan === null) {
                $this->db->update(
                    VL_DB_PREFIX . 'user_subscriptions',
                    ['pending_plan_id' => null, 'pending_plan_effective_at' => null],
                    ['id' => (int) $row['id']],
                );
                continue;
            }

            if ((string) ($row['gateway'] ?? '') === 'paypal' && $this->paypal !== null && $gatewayId !== '') {
                try {
                    $this->paypal->cancelBillingAgreement($gatewayId);
                } catch (\Throwable $e) {
                    error_log('Scheduled plan change: PayPal cancellation failed: ' . $e->getMessage());
                    continue;
                }
            }

            $currentPlan = $this->plans->findById((int) ($row['plan_id'] ?? 0));
            $subscriber  = $this->subscribers->findByUserId((int) ($row['user_id'] ?? 0));

            $this->db->update(
                VL_DB_PREFIX . 'user_subscriptions',
                [
                    'status'                    => 'expired',
                    'pending_plan_effective_at' => null,
                    'expires_at'                => $nowSql,
                    'updated_at'                => $nowSql,
                ],
                ['id' => (int) $row['id']],
            );

            if ($subscriber !== null && $currentPlan !== null) {
                $this->removePlanTag($subscriber, $currentPlan);
            }

            $this->sendPlanChangeDueMail((int) ($row['user_id'] ?? 0), $newPlan, $currentPlan?->getName());

            $applied++;
        }

        // 2. PayPal rows whose paid period (or trial) ends inside the lead
        // window: close the agreement now so PayPal cannot auto-charge the old
        // plan, but keep access until the period actually ends.
        $leadSql = $now->modify('+' . self::PAYPAL_CANCEL_LEAD_HOURS . ' hours')->format('Y-m-d H:i:s');
        $early   = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions'
            . ' WHERE pending_plan_id IS NOT NULL AND pending_plan_effective_at IS NOT NULL'
            . ' AND pending_plan_effective_at > ? AND pending_plan_effective_at <= ?'
            . ' AND status IN (?, ?) AND gateway = ?',
            [$nowSql, $leadSql, 'active', 'trialing', 'paypal'],
        );

        foreach ($early as $row) {
            $newPlan   = $this->plans->findById((int) $row['pending_plan_id']);
            $gatewayId = (string) ($row['gateway_subscription_id'] ?? '');

            if ($newPlan === null || $this->paypal === null || $gatewayId === '') {
                continue;
            }

            try {
                $this->paypal->cancelBillingAgreement($gatewayId);
            } catch (\Throwable $e) {
                error_log('Early plan change cancellation failed: ' . $e->getMessage());
                continue;
            }

            $this->db->update(
                VL_DB_PREFIX . 'user_subscriptions',
                [
                    'status'               => 'cancelling',
                    'cancel_at_period_end' => 1,
                    'cancelled_at'         => $nowSql,
                    'updated_at'           => $nowSql,
                ],
                ['id' => (int) $row['id']],
            );

            $currentPlan = $this->plans->findById((int) ($row['plan_id'] ?? 0));
            $this->sendPlanChangeDueMail((int) ($row['user_id'] ?? 0), $newPlan, $currentPlan?->getName());

            $applied++;
        }

        // 3. Agreements already closed: end access when the paid period runs
        // out. No gateway call and no second mail.
        $ended = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions'
            . ' WHERE status = ? AND expires_at IS NOT NULL AND expires_at <= ?',
            ['cancelling', $nowSql],
        );

        foreach ($ended as $row) {
            if (empty($row['cancel_at_period_end'])) {
                continue;
            }

            $this->db->update(
                VL_DB_PREFIX . 'user_subscriptions',
                [
                    'status'                    => 'expired',
                    'expires_at'                => $nowSql,
                    'pending_plan_id'           => null,
                    'pending_plan_effective_at' => null,
                    'updated_at'                => $nowSql,
                ],
                ['id' => (int) $row['id']],
            );

            $currentPlan = $this->plans->findById((int) ($row['plan_id'] ?? 0));
            $subscriber  = $this->subscribers->findByUserId((int) ($row['user_id'] ?? 0));

            if ($subscriber !== null && $currentPlan !== null) {
                $this->removePlanTag($subscriber, $currentPlan);
            }

            $applied++;
        }

        return $applied;
    }

    private function sendPlanChangeDueMail(int $userId, MembershipPlan $newPlan, ?string $previousPlanName): void
    {
        if ($this->mail === null || $userId <= 0) {
            return;
        }

        $user = $this->db->fetchAssociative(
            'SELECT email, name AS username, locale FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
            [$userId],
        );

        if ($user === false || (string) ($user['email'] ?? '') === '') {
            return;
        }

        $locale = (string) ($user['locale'] ?? '') !== '' ? (string) $user['locale'] : 'en';
        $symbol = $this->db->fetchOne(
            'SELECT ' . $this->db->quoteIdentifier('value') . ' FROM ' . VL_DB_PREFIX . 'settings'
            . ' WHERE ' . $this->db->quoteIdentifier('key') . ' = ? ORDER BY id DESC',
            ['shop_currency_symbol'],
        );

        try {
            $this->mail->sendTemplate(
                (string) $user['email'],
                $this->mail->getTranslator()->get('Approve your new plan', [], $locale),
                'mail/subscription-plan-change-due',
                [
                    'name'               => (string) ($user['username'] ?? ''),
                    'plan_name'          => $newPlan->getName(),
                    'previous_plan_name' => $previousPlanName ?? '',
                    'amount'             => number_format((float) $newPlan->getPrice(), 2, '.', ''),
                    'currency_symbol'    => (string) ($symbol ?: ''),
                    'membership_url'     => absolute_url('/membership', [], ['lang' => $locale]),
                ],
                locale: $locale,
            );
        } catch (\Throwable $e) {
            error_log('Plan change approval mail failed: ' . $e->getMessage());
        }
    }

    /**
     * Revert the last plan change after the gateway could not collect its
     * proration invoice. The Stripe item goes back to the previous plan so the
     * retry is billed at the old price.
     */
    public function rollbackPlanChange(string $gatewaySubscriptionId, string $currency = '', ?string $invoiceId = null): bool
    {
        $row = $this->findByGatewayId($gatewaySubscriptionId);
        if ($row === null) {
            return false;
        }

        $previousPlanId = (int) ($row['previous_plan_id'] ?? 0);
        if ($previousPlanId <= 0) {
            return false;
        }

        $previous = $this->plans->findById($previousPlanId);
        $current  = $this->plans->findById((int) ($row['plan_id'] ?? 0));

        if ($previous === null) {
            $this->db->update(
                VL_DB_PREFIX . 'user_subscriptions',
                ['previous_plan_id' => null, 'plan_changed_at' => null],
                ['id' => (int) $row['id']],
            );

            return false;
        }

        if ((string) ($row['gateway'] ?? '') === 'stripe' && $this->stripe !== null) {
            if ($invoiceId !== null && $invoiceId !== '') {
                try {
                    $this->stripe->voidInvoice($invoiceId);
                } catch (\Throwable $e) {
                    error_log('Plan rollback could not void the failed invoice: ' . $e->getMessage());
                }
            }

            $currency = strtoupper($currency);
            if ($currency === '') {
                $currency = strtoupper((string) ($this->db->fetchOne(
                    'SELECT ' . $this->db->quoteIdentifier('value') . ' FROM ' . VL_DB_PREFIX . 'settings'
                    . ' WHERE ' . $this->db->quoteIdentifier('key') . ' = ? ORDER BY id DESC',
                    ['currency'],
                ) ?: 'USD'));
            }

            try {
                $this->stripe->changeSubscriptionPlan(
                    (string) $row['gateway_subscription_id'],
                    Money::toMinorUnits((float) $previous->getPrice(), $currency),
                    $currency,
                    $previous->getInterval(),
                    $previous->getName(),
                    false,
                );
            } catch (\Throwable $e) {
                error_log('Plan rollback failed at Stripe: ' . $e->getMessage());

                return false;
            }
        }

        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'plan_id'          => $previous->getId(),
                'previous_plan_id' => null,
                'plan_changed_at'  => null,
                'updated_at'       => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
            ['id' => (int) $row['id']],
        );

        $subscriber = $this->subscribers->findByUserId((int) ($row['user_id'] ?? 0));
        if ($subscriber !== null) {
            if ($current !== null) {
                $this->removePlanTag($subscriber, $current);
            }

            if ((string) ($row['status'] ?? '') === 'trialing') {
                $this->assignTrialTag($subscriber, $previous);
            } else {
                $this->assignPlanTag($subscriber, $previous);
            }
        }

        $orderId = (int) $this->db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'orders WHERE subscription_id = ? ORDER BY id DESC LIMIT 1',
            [(string) $row['gateway_subscription_id']],
        );
        if ($orderId > 0) {
            $this->db->insert(VL_DB_PREFIX . 'order_logs', [
                'order_id'   => $orderId,
                'event'      => 'subscription_plan_change_rolled_back',
                'type'       => 'system',
                'note'       => sprintf('Payment failed; reverted to %s.', $previous->getName()),
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ]);
        }

        return true;
    }

    public function findActiveByUserId(int $userId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions' . ' WHERE user_id = ? AND status IN (?, ?, ?) ORDER BY id DESC LIMIT 1',
            [$userId, 'active', 'trialing', 'cancelling'],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
        return $row !== false ? $row : null;
    }

    public function findPlanById(int $planId): ?MembershipPlan
    {
        return $this->plans->findById($planId);
    }

    /**
     * Cancels one subscription found by its gateway reference. Used by the
     * public cancellation page, which resolves the subscription from an order
     * number and the customer email instead of a session. Already cancelled
     * agreements are left untouched so a repeated declaration stays harmless.
     */
    public function cancelByGatewayId(string $gatewaySubscriptionId, bool $failOnGatewayError = true): bool
    {
        if ($gatewaySubscriptionId === '') {
            return false;
        }

        $row = $this->findByGatewayId($gatewaySubscriptionId);
        if ($row === null) {
            return false;
        }

        if (in_array((string) ($row['status'] ?? ''), ['cancelling', 'cancelled'], true)) {
            return true;
        }

        $this->cancelSubscriptionRow($row, $failOnGatewayError);

        return true;
    }

    public function cancelByUserId(int $userId): void
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions' . ' WHERE user_id = ? AND status IN (?, ?, ?)',
            [$userId, 'active', 'trialing', 'cancelling'],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );

        foreach ($rows as $row) {
            $this->cancelSubscriptionRow($row);
        }
    }

    private function cancelSubscriptionRow(array $row, bool $failOnGatewayError = false): void
    {
        $subscriptionId = (int) $row['id'];
        $gatewayId      = (string) ($row['gateway_subscription_id'] ?? '');
        $gateway        = (string) ($row['gateway'] ?? '');
        $planId         = (int) ($row['plan_id'] ?? 0);
        $userId         = (int) ($row['user_id'] ?? 0);

        // Lifetime purchases have no gateway agreement to cancel.
        $isLifetime = str_starts_with($gatewayId, self::LIFETIME_PREFIX);

        $immediateCancel = false;
        if ($gatewayId !== '' && !$isLifetime) {
            try {
                if ($gateway === 'stripe' && $this->stripe !== null) {
                    // Period-end cancellation: the customer keeps access until
                    // the subscription.deleted event arrives.
                    $this->stripe->cancelSubscription($gatewayId);
                } elseif ($gateway === 'paypal' && $this->paypal !== null) {
                    // Billing agreements terminate immediately at PayPal.
                    $this->paypal->cancelBillingAgreement($gatewayId);
                    $immediateCancel = true;
                }
            } catch (\Throwable $e) {
                error_log('Failed to cancel subscription at gateway: ' . $e->getMessage());

                // Self-service callers must not report a cancellation the
                // gateway never received: billing would continue silently.
                if ($failOnGatewayError) {
                    throw new \RuntimeException('Gateway cancellation failed: ' . $e->getMessage(), 0, $e);
                }
            }
        }

        $now     = new \DateTimeImmutable();
        $status  = ($immediateCancel || $isLifetime) ? 'cancelled' : 'cancelling';
        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'status'                    => $status,
                'cancel_at_period_end'      => ($immediateCancel || $isLifetime) ? 0 : 1,
                'cancelled_at'              => $now->format('Y-m-d H:i:s'),
                'pending_plan_id'           => null,
                'pending_plan_effective_at' => null,
                'previous_plan_id'          => null,
                'plan_changed_at'           => null,
                'updated_at'                => $now->format('Y-m-d H:i:s'),
            ],
            ['id' => $subscriptionId],
        );

        if ($gatewayId !== '') {
            $this->setOrderStatus($gatewayId, 'cancelled');
        }

        // Immediate terminations revoke access right away: drop the plan tag.
        if (($immediateCancel || $isLifetime) && $planId > 0 && $userId > 0) {
            $plan       = $this->plans->findById($planId);
            $subscriber = $this->subscribers->findByUserId($userId);
            if ($plan !== null && $subscriber !== null) {
                $this->removePlanTag($subscriber, $plan);
            }
        }
    }

    private function setOrderStatus(string $gatewaySubscriptionId, string $status): void
    {
        $this->db->update(
            VL_DB_PREFIX . 'orders',
            [
                'status'     => $status,
                'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
            ['subscription_id' => $gatewaySubscriptionId, 'order_type' => 'subscription'],
        );
    }

    public function findByGatewayId(string $gatewaySubscriptionId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions' . ' WHERE gateway_subscription_id = ?',
            [$gatewaySubscriptionId],
            [ParameterType::STRING],
        );
        return $row !== false ? $row : null;
    }

    /**
     * The account is going away: stop every agreement that could still charge
     * the customer, not just the newest one. A gateway failure is logged and
     * never blocks the deletion.
     */
    public function endForDeletedUser(int $userId): void
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions'
            . ' WHERE user_id = ? AND status IN (?, ?, ?, ?)',
            [$userId, 'active', 'trialing', 'cancelling', 'past_due'],
        );

        foreach ($rows as $row) {
            $gatewayId = (string) ($row['gateway_subscription_id'] ?? '');
            $gateway   = (string) ($row['gateway'] ?? '');

            if ($gatewayId !== '' && !str_starts_with($gatewayId, self::LIFETIME_PREFIX)) {
                try {
                    if ($gateway === 'stripe' && $this->stripe !== null) {
                        // Stripe keeps retrying the open invoice of an overdue
                        // subscription until the subscription itself is gone.
                        $row['status'] === 'past_due'
                            ? $this->stripe->cancelImmediately($gatewayId)
                            : $this->stripe->cancelSubscription($gatewayId);
                    } elseif ($gateway === 'paypal' && $this->paypal !== null) {
                        $this->paypal->cancelBillingAgreement($gatewayId);
                    }
                } catch (\Throwable $e) {
                    error_log('[Account] Subscription ' . $gatewayId . ' not cancelled on account deletion: ' . $e->getMessage());
                }
            }

            $this->db->update(VL_DB_PREFIX . 'user_subscriptions', [
                'status'     => 'cancelled',
                'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ], ['id' => (int) $row['id']]);
        }
    }

    public function terminateByUserId(int $userId): void
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'user_subscriptions' . ' WHERE user_id = ? AND status IN (?, ?, ?)',
            [$userId, 'active', 'trialing', 'cancelling'],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );

        foreach ($rows as $row) {
            $this->terminateSubscriptionRow($row);
        }
    }

    private function terminateSubscriptionRow(array $row): void
    {
        $subscriptionId = (int) $row['id'];
        $gatewayId      = (string) ($row['gateway_subscription_id'] ?? '');
        $gateway        = (string) ($row['gateway'] ?? '');
        $planId         = (int) ($row['plan_id'] ?? 0);
        $userId         = (int) ($row['user_id'] ?? 0);

        $isLifetime = str_starts_with($gatewayId, self::LIFETIME_PREFIX);

        $immediateCancel = false;
        if ($gatewayId !== '' && !$isLifetime) {
            try {
                if ($gateway === 'stripe' && $this->stripe !== null) {
                    // Terminate is the operator's hard stop: end the agreement
                    // now instead of scheduling a period-end cancellation.
                    $this->stripe->cancelImmediately($gatewayId);
                    $immediateCancel = true;
                } elseif ($gateway === 'paypal' && $this->paypal !== null) {
                    $this->paypal->cancelBillingAgreement($gatewayId);
                    $immediateCancel = true;
                }
            } catch (\Throwable $e) {
                error_log('Failed to cancel subscription at gateway: ' . $e->getMessage());
            }
        }

        // Only claim a hard termination when the gateway confirmed it; a failed
        // PayPal cancellation that still bills must stay visible as cancelling.
        $now    = new \DateTimeImmutable();
        $status = ($immediateCancel || $isLifetime) ? 'cancelled' : 'cancelling';
        $this->db->update(
            VL_DB_PREFIX . 'user_subscriptions',
            [
                'status'                    => $status,
                'cancelled_at'              => $now->format('Y-m-d H:i:s'),
                'cancel_at_period_end'      => 0,
                'expires_at'                => $now->format('Y-m-d H:i:s'),
                'trial_ends_at'             => null,
                'pending_plan_id'           => null,
                'pending_plan_effective_at' => null,
                'previous_plan_id'          => null,
                'plan_changed_at'           => null,
                'updated_at'                => $now->format('Y-m-d H:i:s'),
            ],
            ['id' => $subscriptionId],
        );

        if ($gatewayId !== '') {
            $this->setOrderStatus($gatewayId, 'cancelled');
        }

        if (($immediateCancel || $isLifetime) && $planId > 0 && $userId > 0) {
            $plan       = $this->plans->findById($planId);
            $subscriber = $this->subscribers->findByUserId($userId);
            if ($plan !== null && $subscriber !== null) {
                $this->removePlanTag($subscriber, $plan);
            }
        }
    }
}
