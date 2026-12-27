<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Front;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Membership\SignupOrderLogger;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Application\Shop\CouponValidator;
use ValeApp\Domain\Membership\Entity\MembershipPlan;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shop\Entity\Coupon;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\ExchangeRate\ExchangeRateService;
use ValeApp\Infrastructure\Payment\Money;
use ValeApp\Infrastructure\Payment\PaymentConfirmation;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Payment\StripeGateway;
use ValeApp\Infrastructure\Persistence\CouponHoldStore;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;

final class MembershipCheckoutController
{
    public function __construct(
        private readonly Twig $twig,
        private readonly PlanRepositoryInterface $plans,
        private readonly SessionManager $session,
        private readonly DbalSettingsRepository $settings,
        private readonly Connection $db,
        private readonly SubscriptionService $subscriptionService,
        private readonly SubscriberRepositoryInterface $subscribers,
        private readonly StripeGateway $stripe,
        private readonly PayPalGateway $paypal,
        private readonly MailService $mailer,
        private readonly UserRepositoryInterface $users,
        private readonly ExchangeRateService $exchangeRates,
        private readonly ?OrderLogRepositoryInterface $orderLogs = null,
        private readonly ?CouponRepositoryInterface $coupons = null,
        private readonly ?CouponValidator $couponValidator = null,
        private readonly ?OrderRepositoryInterface $orders = null,
        private readonly ?SignupOrderLogger $signupLogger = null,
        private readonly ?EventDispatcherInterface $events = null,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $plans              = $this->plans->findAllActive();
        $activeSubscription = null;
        $userId             = $this->session->get('user_id');

        if ($userId !== null) {
            $sub = $this->subscriptionService->findActiveByUserId((int) $userId);
            if ($sub !== null) {
                $plan               = $this->plans->findById((int) $sub['plan_id']);
                $sub['plan']        = $plan;
                $activeSubscription = $sub;
            }

            $plans = array_map(
                fn (MembershipPlan $plan): MembershipPlan => $this->subscriptionService->planForUser($plan, (int) $userId),
                $plans,
            );
        }

        $stripeKey = $this->settings->get('stripe_publishable_key', '');

        return $this->twig->render($response, 'membership/plans.twig', [
            'plans'                => $plans,
            'active_subscription'  => $activeSubscription,
            'change_plans'         => $this->subscriptionService->changePlanOptions($activeSubscription),
            'change_plan_later'    => ($activeSubscription['gateway'] ?? '') === 'paypal',
            'pending_plan'         => $userId !== null ? $this->subscriptionService->findPendingPlanByUserId((int) $userId) : null,
            'pending_effective_at' => $activeSubscription['pending_plan_effective_at'] ?? null,
            'stripe_key'           => $stripeKey,
        ]);
    }

    public function checkout(Request $request, Response $response, array $args): Response
    {
        $planId = (int) ($args['id'] ?? 0);
        $plan   = $this->plans->findById($planId);
        if ($plan === null || !$plan->isActive()) {
            $this->session->flash('error', __('Plan not found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $userId = $this->session->get('user_id');
        if ($userId === null) {
            $this->session->set('redirect_after_login', $this->membershipPrefix() . '/checkout/' . $planId);
            return $response->withHeader('Location', $this->loginUrl() . '?redirect=' . urlencode($this->membershipPrefix() . '/checkout/' . $planId))->withStatus(302);
        }

        $subscriber = $this->subscribers->findByUserId((int) $userId);
        if ($subscriber === null) {
            $user = $this->users->findById((int) $userId);
            if ($user !== null) {
                $emailStr    = (string) $user->getEmail();
                $existingSub = $this->subscribers->findByEmail($emailStr);
                if ($existingSub !== null) {
                    $existingSub->setUserId($user->getId());
                    $this->subscribers->save($existingSub);
                    $subscriber = $existingSub;
                } else {
                    $subscriber = new Subscriber($emailStr, bin2hex(random_bytes(16)));
                    $subscriber->setName($user->getName());
                    $subscriber->setStatus('active');
                    $subscriber->setUserId($user->getId());
                    $subscriber->setTier('free');
                    $subscriber->setSubscribedAt(new \DateTimeImmutable());
                    $subscriber->confirm();
                    $this->subscribers->save($subscriber);
                    $this->events?->doAction('subscriber.created', $subscriber);
                }
            } else {
                $this->session->flash('error', __('User not found.'));
                return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
            }
        }

        $existingSub = $this->subscriptionService->findActiveByUserId((int) $userId);
        if ($existingSub !== null) {
            $this->session->flash('error', __('You already have an active subscription.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $stripeEnabled      = (bool) $this->settings->get('stripe_enabled', '0');
        $paypalEnabled      = (bool) $this->settings->get('paypal_enabled', '0');
        $stripeKey          = $this->settings->get('stripe_publishable_key', '');
        $stripeLabel        = $this->settings->get('stripe_label', 'Credit / Debit Card');
        $paypalLabel        = $this->settings->get('paypal_label', 'PayPal');

        return $this->twig->render($response, 'membership/checkout.twig', [
            'plan'             => $this->subscriptionService->planForUser($plan, (int) $userId),
            'stripe_key'       => $stripeKey,
            'stripe_enabled'   => $stripeEnabled,
            'paypal_enabled'   => $paypalEnabled,
            'stripe_label'     => $stripeLabel,
            'paypal_label'     => $paypalLabel,
            'policy_links'     => $this->policyLinks(),
        ]);
    }

    public function createSubscription(Request $request, Response $response): Response
    {
        $body   = (array) $request->getParsedBody();
        $planId = (int) ($body['plan_id'] ?? 0);

        $plan = $this->plans->findById($planId);
        if ($plan === null || !$plan->isActive()) {
            $this->session->flash('error', __('Plan not found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $userId = $this->session->get('user_id');
        if ($userId === null) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $subscriber = $this->subscribers->findByUserId((int) $userId);
        if ($subscriber === null) {
            $this->session->flash('error', __('Subscriber not found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $user = $this->fetchUser((int) $userId);
        if ($user === null) {
            $this->session->flash('error', __('User not found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        // The checkout page refuses this too, but a second tab or a repeated
        // submit would still start another paid agreement.
        if ($this->subscriptionService->findActiveByUserId((int) $userId) !== null) {
            $this->session->flash('error', __('You already have an active subscription.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $plan = $this->subscriptionService->planForUser($plan, (int) $userId);

        $paymentMethod = is_string($body['payment_method'] ?? null) && $body['payment_method'] !== ''
            ? $body['payment_method']
            : (string) $plan->getGateway();
        if (!in_array($paymentMethod, ['stripe', 'paypal'], true)) {
            $this->session->flash('error', __('Payment method not configured.'));
            return $response->withHeader('Location', $this->membershipPrefix() . '/checkout/' . $planId)->withStatus(302);
        }
        $gatewayEnabled = $this->settings->get($paymentMethod . '_enabled', null);
        if ($gatewayEnabled !== null && $gatewayEnabled !== '1') {
            $this->session->flash('error', __('Payment method not configured.'));
            return $response->withHeader('Location', $this->membershipPrefix() . '/checkout/' . $planId)->withStatus(302);
        }

        $couponCode = strtoupper(trim(is_string($body['coupon_code'] ?? null) ? $body['coupon_code'] : ''));
        $discount   = 0.0;
        $duration   = 'once';

        if ($couponCode !== '' && $this->coupons !== null) {
            $result = $this->validatePlanCoupon($couponCode, $planId);
            if (!$result['valid']) {
                return $this->couponRedirectError($response, $planId, (string) $result['error']);
            }

            /** @var Coupon $coupon */
            $coupon = $result['coupon'];

            $userEmail = strtolower(trim((string) ($user['email'] ?? '')));

            if ($coupon->isOnlyUsers() && $userId === null) {
                return $this->couponRedirectError($response, $planId, 'This coupon requires you to be logged in.');
            }

            $allowedEmails = $coupon->getAllowedEmails();
            if (!empty($allowedEmails)
                && (!in_array($userEmail, $allowedEmails, true) || !$this->hasConfirmedEmail((int) $userId))
            ) {
                return $this->couponRedirectError(
                    $response,
                    $planId,
                    'This coupon is not valid for your email address.'
                );
            }

            if ($coupon->getMaxUsesPerEmail() > 0 && $userEmail !== '') {
                $emailUses = $this->countCouponUsesForEmail($coupon->getCode(), $userEmail);
                if ($emailUses >= $coupon->getMaxUsesPerEmail()) {
                    return $this->couponRedirectError(
                        $response,
                        $planId,
                        'You have already reached the maximum usage limit for this coupon.'
                    );
                }
            }

            if (!$this->holdCoupon($coupon, (int) $userId, $paymentMethod)) {
                return $this->couponRedirectError($response, $planId, __('This coupon has no uses left at the moment.'));
            }

            $discount = $coupon->calculateDiscount((float) $plan->getPrice());
            $duration = $coupon->getMembershipDuration();
        }

        $this->session->set('membership_coupon_code_' . $planId, $couponCode ?: null);
        $this->session->set('membership_discount_amount_' . $planId, $discount > 0 ? $discount : null);
        $this->session->set('membership_coupon_duration_' . $planId, $duration);
        $this->session->set('membership_trial_days_' . $planId, $plan->getTrialDays());

        return match ($paymentMethod) {
            'stripe' => $this->createStripeSubscription($request, $response, $plan, $subscriber, $user, $discount, $duration, $couponCode),
            'paypal' => $this->createPayPalSubscription($request, $response, $plan, $subscriber, $user, $discount, $duration, $couponCode),
            default  => $this->createStripeSubscription($request, $response, $plan, $subscriber, $user, $discount, $duration, $couponCode),
        };
    }

    public function stripeReturn(Request $request, Response $response): Response
    {
        $sessionId = $request->getQueryParams()['session_id'] ?? '';
        $sessionId = is_string($sessionId) ? $sessionId : '';
        if ($sessionId === '') {
            $this->session->flash('error', __('Stripe session ID missing.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $userId = $this->session->get('user_id');
        if ($userId === null) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $planId = (int) ($this->session->get('stripe_pending_plan_id', 0));
        if ($planId === 0) {
            $this->session->flash('error', __('Session expired. Please try again.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $plan = $this->plans->findById($planId);
        if ($plan === null) {
            $this->session->flash('error', __('Plan not found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $subscriber = $this->subscribers->findByUserId((int) $userId);
        if ($subscriber === null) {
            $this->session->flash('error', __('Subscriber not found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $user = $this->fetchUser((int) $userId);

        try {
            $session = $this->stripe->retrieveCheckoutSession($sessionId);

            if ($session['payment_status'] !== 'paid' && $session['payment_status'] !== 'no_payment_required') {
                throw new \RuntimeException('Payment not completed.');
            }
            $this->assertOwnStripeSession($session, $sessionId, $planId, (int) $userId);

            $grantedTrial = $session['metadata']['trial_days'] ?? null;
            $plan         = SubscriptionService::withTrialDays($plan, is_numeric($grantedTrial) ? (int) $grantedTrial : null);

            $stripeSubId = $session['subscription'] ?? ('LIFETIME-' . ($session['payment_intent'] ?? $sessionId));

            $hasTrial    = $plan->getTrialDays() > 0 && $plan->getInterval() !== 'one_time';
            $trialEndsAt = $hasTrial
                ? new \DateTimeImmutable('+' . $plan->getTrialDays() . ' days')
                : null;

            $this->subscriptionService->createSubscription(
                (int) $userId,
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

            $customerData = [
                'name'  => $user['username'] ?? '',
                'email' => $user['email']    ?? '',
            ];

            // Record what Stripe collected, not what the plan costs today.
            $amountCharged     = (int) ($session['amount_total'] ?? 0);
            $currency          = strtoupper((string) ($session['currency'] ?? '')) ?: $this->orderCurrency();
            $chargedPrice      = Money::fromMinorUnits($amountCharged, $currency);
            $isFreeTrialSignup = $hasTrial && $amountCharged <= 0;
            $orderId           = null;

            if (!$isFreeTrialSignup) {
                $orderId = $this->subscriptionService->recordPayment(
                    (int) $userId,
                    $plan,
                    'stripe',
                    $stripeSubId,
                    $chargedPrice,
                    $currency,
                    $customerData,
                    'signup:' . $stripeSubId,
                );
            } else {
                $orderId = $this->subscriptionService->recordTrialStart(
                    (int) $userId,
                    $plan,
                    'stripe',
                    $stripeSubId,
                    $currency,
                    $customerData,
                );
            }

            $this->stampMembershipCoupon((int) $orderId, $planId, $currency);

            $this->signupLogger?->log(
                $orderId,
                $isFreeTrialSignup
                    ? __('Free trial started.')
                    : __('Subscription created via Stripe Checkout.'),
                (int) $userId,
                (string) ($user['username'] ?? ''),
            );

            $localSub   = $this->subscriptionService->findActiveByUserId((int) $userId);
            $subExpires = $localSub['expires_at'] ?? null;
            $this->sendSubscriptionMail(
                $hasTrial ? 'trial_started' : 'welcome',
                (int) $userId,
                $plan->getName(),
                $subExpires ? (new \DateTimeImmutable($subExpires))->format('Y-m-d') : null,
                $hasTrial ? $this->formatPlanPrice($plan, $planId, $currency) : $chargedPrice,
                $trialEndsAt !== null ? $trialEndsAt->format('Y-m-d') : null,
            );

            $this->session->set('stripe_pending_plan_id', null);
            $this->session->set('stripe_pending_session_id', null);
            $this->clearMembershipCouponSession($planId);
            $this->session->flash('success', __('Subscription created successfully!'));
            return $response->withHeader('Location', $this->accountPrefix() . '/subscription')->withStatus(302);
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->providerError('Stripe return', $e));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }
    }


    public function paypalReturn(Request $request, Response $response): Response
    {
        $params = array_filter($request->getQueryParams(), is_string(...));

        $token   = $params['token']    ?? '';
        $baToken = $params['ba_token'] ?? '';

        $userId = $this->session->get('user_id');
        if ($userId === null) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $planId = (int) ($this->session->get('paypal_pending_plan_id', 0));
        if ($planId === 0) {
            $this->session->flash('error', __('Session expired. Please try again.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $plan = $this->plans->findById($planId);
        if ($plan === null) {
            $this->session->flash('error', __('Plan not found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        // Handle one-time payment return
        if ($plan->getInterval() === 'one_time') {
            $paymentId = $params['paymentId'] ?? $token;
            if ($paymentId === '') {
                $this->session->flash('error', __('PayPal payment ID missing.'));
                return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
            }
            return $this->paypalOneTimeReturn($request, $response, $paymentId);
        }

        $agreementToken = $token !== '' ? $token : $baToken;
        if ($agreementToken === '') {
            $this->session->flash('error', __('PayPal return token missing.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $subscriber = $this->subscribers->findByUserId((int) $userId);
        if ($subscriber === null) {
            $this->session->flash('error', __('Subscriber not found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $user = $this->fetchUser((int) $userId);

        try {
            $expectedAgreement = (string) ($this->session->get('paypal_pending_agreement_token') ?? '');
            if ($expectedAgreement !== '' && !hash_equals($expectedAgreement, $agreementToken)) {
                throw new \RuntimeException('The payment agreement does not belong to this checkout.');
            }

            // Nothing is charged before this call, so a coupon that was used up
            // while the customer was at PayPal can still be refused.
            $couponCode = (string) ($this->session->get('membership_coupon_code_' . $planId) ?? '');
            $coupon     = $couponCode !== '' ? $this->coupons?->findByCode($couponCode) : null;
            if ($coupon !== null && !$this->holdCoupon($coupon, (int) $userId, 'paypal')) {
                return $this->couponRedirectError($response, $planId, __('This coupon has no uses left at the moment.'));
            }

            $grantedTrial = $this->session->get('membership_trial_days_' . $planId);
            $plan         = SubscriptionService::withTrialDays($plan, is_numeric($grantedTrial) ? (int) $grantedTrial : null);

            $agreement = $this->paypal->executeBillingAgreement($agreementToken);

            $trialEndsAt = $plan->getTrialDays() > 0
                ? new \DateTimeImmutable('+' . $plan->getTrialDays() . ' days')
                : null;

            $this->subscriptionService->createSubscription(
                (int) $userId,
                $plan,
                'paypal',
                $agreement['id'],
                $plan->getTrialDays() > 0 ? 'trialing' : 'active',
                $trialEndsAt,
            );

            if ($plan->getTrialDays() > 0 && $plan->getTrialTag() !== null && $plan->getTrialTag() !== '') {
                $this->subscriptionService->assignTrialTag($subscriber, $plan);
            } else {
                $this->subscriptionService->assignPlanTag($subscriber, $plan);
            }

            $customerData = [
                'name'  => $user['username'] ?? '',
                'email' => $user['email']    ?? '',
            ];

            // Only the setup fee (first period, paid trial or discounted price)
            // is collected when the agreement is executed.
            $currency = (string) ($this->session->get('membership_charge_currency_' . $planId) ?: $this->orderCurrency());
            $charged  = (float) ($this->session->get('membership_setup_fee_' . $planId) ?? 0.0);
            $hasTrial = $plan->getTrialDays() > 0;
            if ($charged <= 0.0 && !$hasTrial) {
                $charged = (float) $this->formatPlanPrice($plan, $planId, $currency);
            }
            $isFreeTrialSignup = $hasTrial && $charged <= 0.0;
            $orderId           = null;

            if (!$isFreeTrialSignup) {
                $orderId = $this->subscriptionService->recordPayment(
                    (int) $userId,
                    $plan,
                    'paypal',
                    $agreement['id'],
                    (string) $charged,
                    $currency,
                    $customerData,
                    'signup:' . $agreement['id'],
                );
            } else {
                $orderId = $this->subscriptionService->recordTrialStart(
                    (int) $userId,
                    $plan,
                    'paypal',
                    $agreement['id'],
                    $currency,
                    $customerData,
                );
            }

            $this->stampMembershipCoupon((int) $orderId, $planId, $currency);

            $this->signupLogger?->log(
                $orderId,
                $isFreeTrialSignup
                    ? __('Free trial started.')
                    : __('Subscription created via PayPal.'),
                (int) $userId,
                (string) ($user['username'] ?? ''),
            );

            $localSub   = $this->subscriptionService->findActiveByUserId((int) $userId);
            $subExpires = $localSub['expires_at'] ?? null;
            $this->sendSubscriptionMail(
                $hasTrial ? 'trial_started' : 'welcome',
                (int) $userId,
                $plan->getName(),
                $subExpires ? (new \DateTimeImmutable($subExpires))->format('Y-m-d') : null,
                $hasTrial ? $this->formatPlanPrice($plan, $planId, $currency) : (string) $charged,
                $trialEndsAt !== null ? $trialEndsAt->format('Y-m-d') : null,
            );

            $this->session->set('paypal_pending_plan_id', null);
            $this->session->set('paypal_pending_agreement_token', null);
            $this->clearMembershipCouponSession($planId);
            $this->session->flash('success', __('PayPal subscription created successfully!'));
            return $response->withHeader('Location', $this->accountPrefix() . '/subscription')->withStatus(302);
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->providerError('PayPal return', $e));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }
    }

    private function paypalOneTimeReturn(Request $request, Response $response, string $paymentId): Response
    {
        $userId = $this->session->get('user_id');
        $planId = (int) ($this->session->get('paypal_pending_plan_id', 0));

        $plan = $this->plans->findById($planId);
        if ($plan === null) {
            $this->session->flash('error', __('Plan not found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        // Idempotency: a webhook may already have completed this purchase.
        $gatewaySubId = 'LIFETIME-' . $paymentId;
        if ($this->subscriptionService->findByGatewayId($gatewaySubId) !== null) {
            $this->session->set('paypal_pending_plan_id', null);
            $this->session->set('paypal_pending_agreement_token', null);
            $this->clearMembershipCouponSession($planId);
            $this->session->flash('info', __('Life-time membership is already active.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/subscription')->withStatus(302);
        }

        $subscriber = $this->subscribers->findByUserId((int) $userId);
        $user       = $this->fetchUser((int) $userId);

        // PayPal order ids are visible to the buyer: without this check any paid
        // order, however cheap, could be handed in for the membership.
        $expectedPayment = (string) ($this->session->get('paypal_pending_payment_id') ?? '');

        try {
            if ($expectedPayment !== '' && !hash_equals($expectedPayment, $paymentId)) {
                throw new \RuntimeException('The payment does not belong to this checkout.');
            }

            try {
                $result = $this->paypal->verifyPayment($paymentId);
            } catch (\Throwable) {
                // The webhook may have captured the order milliseconds before
                // the browser returned (ORDER_ALREADY_CAPTURED). Check the
                // order status instead of failing the purchase.
                $result = $this->paypal->getOrderStatus($paymentId)
                    ?? throw new \RuntimeException('Payment could not be verified.');
            }

            if ($result['status'] !== 'paid') {
                throw new \RuntimeException('Payment not completed.');
            }

            $pendingOrder = $this->orders?->findByOrderNumber(
                (string) ($this->session->get('paypal_pending_order_number') ?? ''),
            );
            if ($pendingOrder !== null && $pendingOrder->getSubscriptionId() === $gatewaySubId) {
                $mismatch = PaymentConfirmation::mismatch($pendingOrder, $result, true);
                if ($mismatch !== null) {
                    throw new \RuntimeException('Payment rejected: ' . $mismatch . '.');
                }
                $this->subscriptionService->activateLifetimeOrder(
                    (int) $pendingOrder->getId(),
                    (string) ($result['transaction_id'] ?? $paymentId),
                );
            } else {
                // Checkouts started before the pending order existed.
                $currency  = $this->orderCurrency();
                $price     = $this->formatPlanPrice($plan, $planId, $currency);
                $paidOrder = (string) ($result['order_number'] ?? '');
                if (($paidOrder !== '' && !str_starts_with($paidOrder, 'SUB-PAY-'))
                    || (isset($result['amount']) && (int) $result['amount'] < Money::toMinorUnits((float) $price, $currency))
                    || (isset($result['currency']) && strtoupper((string) $result['currency']) !== strtoupper($currency))
                ) {
                    throw new \RuntimeException('The payment does not belong to this checkout.');
                }

                $this->subscriptionService->createSubscription((int) $userId, $plan, 'paypal', $gatewaySubId);
                if ($subscriber !== null) {
                    $this->subscriptionService->assignPlanTag($subscriber, $plan);
                }
                $orderId = $this->subscriptionService->recordPayment(
                    (int) $userId,
                    $plan,
                    'paypal',
                    $gatewaySubId,
                    $price,
                    $currency,
                    [
                        'name'  => $user['username'] ?? '',
                        'email' => $user['email']    ?? '',
                    ]
                );
                $this->stampMembershipCoupon((int) $orderId, $planId, $currency);
            }

            $this->session->set('paypal_pending_payment_id', null);
            $this->session->set('paypal_pending_order_number', null);
            $this->session->set('paypal_pending_plan_id', null);
            $this->session->set('paypal_pending_agreement_token', null);
            $this->clearMembershipCouponSession($planId);
            $this->session->flash('success', __('Life-time membership active!'));
            return $response->withHeader('Location', $this->accountPrefix() . '/subscription')->withStatus(302);
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->providerError('PayPal payment', $e));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }
    }

    /**
     * Switches a running Stripe subscription to another recurring plan.
     * Stripe prorates the difference, so no checkout round trip is involved.
     */
    public function changePlan(Request $request, Response $response): Response
    {
        $userId = $this->session->get('user_id');
        if ($userId === null) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $planId = (int) ($request->getParsedBody()['plan_id'] ?? 0);
        $plan   = $this->plans->findById($planId);

        if ($plan === null || !$plan->isActive()) {
            $this->session->flash('error', __('Plan not found.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/subscription')->withStatus(302);
        }

        try {
            $amountCents = Money::toMinorUnits((float) $plan->getPrice() * $this->orderFxRate(), $this->orderCurrency());
            $result      = $this->subscriptionService->requestPlanChange((int) $userId, $plan, $amountCents, $this->orderCurrency());
        } catch (\Throwable $e) {
            $this->session->flash('error', __('Plan change failed: :message', [
                ':message' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'),
            ]));
            return $response->withHeader('Location', $this->redirectTarget($request))->withStatus(302);
        }

        if ($result === 'scheduled') {
            $this->session->flash('success', __('Your plan will change to :plan at the end of the current billing period.', [
                ':plan' => $plan->getName(),
            ]));
        } else {
            $this->session->flash('success', __('Your plan has been changed to :plan.', [':plan' => e($plan->getName())]));
        }

        return $response->withHeader('Location', $this->redirectTarget($request))->withStatus(302);
    }

    public function cancelPlanChange(Request $request, Response $response): Response
    {
        $userId = $this->session->get('user_id');
        if ($userId === null) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        if ($this->subscriptionService->cancelScheduledPlanChange((int) $userId)) {
            $this->session->flash('success', __('Scheduled plan change cancelled.'));
        }

        return $response->withHeader('Location', $this->redirectTarget($request))->withStatus(302);
    }

    private function redirectTarget(Request $request): string
    {
        $referer = (string) $request->getHeaderLine('Referer');

        if ($referer !== '' && str_contains($referer, $this->membershipPrefix())) {
            return $this->membershipPrefix();
        }

        return $this->accountPrefix() . '/subscription';
    }

    public function cancel(Request $request, Response $response): Response
    {
        $userId = $this->session->get('user_id');

        if ($request->getMethod() === 'GET') {
            $this->session->flash('info', __('Subscription checkout cancelled.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        if ($userId === null) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $sub = $this->subscriptionService->findActiveByUserId((int) $userId);
        if ($sub === null) {
            $this->session->flash('error', __('No active subscription found.'));
            return $response->withHeader('Location', $this->membershipPrefix())->withStatus(302);
        }

        $user = $this->fetchUser((int) $userId);

        try {
            $gateway      = (string) ($sub['gateway'] ?? '');
            $gatewaySubId = (string) ($sub['gateway_subscription_id'] ?? '');
            $isLifetime   = str_starts_with($gatewaySubId, SubscriptionService::LIFETIME_PREFIX);

            if ($gatewaySubId !== '') {
                if (!$this->subscriptionService->cancelByGatewayId($gatewaySubId, true)) {
                    throw new \RuntimeException(__('Subscription could not be found.'));
                }
            } else {
                $this->subscriptionService->cancelSubscription($gatewaySubId);
            }

            $orderRow = $this->db->fetchAssociative(
                'SELECT id FROM ' . VL_DB_PREFIX . 'orders' . ' WHERE subscription_id = ? AND order_type = ? ORDER BY id DESC LIMIT 1',
                [$gatewaySubId, 'subscription'],
            );

            if ($orderRow !== false) {
                $this->orderLogs?->add(
                    (int) $orderRow['id'],
                    'subscription_cancelled',
                    __('Cancelled by user.'),
                    'user',
                    (int) $userId,
                    $user['username'] ?? '',
                );
            }

            $planName = trim((string) ($sub['plan_name'] ?? ''));
            if ($planName === '') {
                $planName = $this->plans->findById((int) ($sub['plan_id'] ?? 0))?->getName() ?? '';
            }
            if ($planName === '') {
                $planName = 'Membership';
            }

            $expiresAt = !empty($sub['expires_at']) ? (new \DateTimeImmutable($sub['expires_at']))->format('Y-m-d') : null;
            $this->sendSubscriptionMail('cancelled', (int) $userId, $planName, $expiresAt);

            if ($gateway === 'paypal' || $isLifetime) {
                $this->session->flash('success', __('Your subscription has been cancelled.'));
            } else {
                $this->session->flash('success', __('Subscription will be cancelled at the end of the billing period.'));
            }
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->providerError('Cancellation', $e));
        }

        return $response->withHeader('Location', $this->accountPrefix() . '/subscription')->withStatus(302);
    }

    public function stripeCheckoutSession(Request $request, Response $response): Response
    {
        return $this->createSubscription($request, $response);
    }

    private function createStripeSubscription(Request $request, Response $response, MembershipPlan $plan, Subscriber $subscriber, array $user, float $discount = 0.0, string $duration = 'once', string $couponCode = ''): Response
    {
        $planId = $plan->getId();
        $appUrl = __require_app_url();

        try {
            $customer = $this->stripe->createCustomer($user['email'], $user['username'] ?? '');

            $interval = match ($plan->getInterval()) {
                'daily'   => 'daily',
                'weekly'  => 'weekly',
                'monthly' => 'monthly',
                'yearly'  => 'yearly',
                default   => null,
            };

            $currency       = $this->orderCurrency();
            $fxRate         = $this->orderFxRate();

            $basePrice      = (float) $plan->getPrice();
            $priceToCharge  = $basePrice;

            // Invoice items only reach subscription invoices, so a one-time
            // price has to carry its discount itself.
            if ($discount > 0.0 && ($duration === 'forever' || $interval === null)) {
                $priceToCharge = max(0.0, $basePrice - $discount);
            }

            $planPriceCents = Money::toMinorUnits($priceToCharge * $fxRate, $currency);

            $trialDays = $plan->getTrialDays() > 0 && $interval !== null ? $plan->getTrialDays() : null;

            $trialPriceRaw = (float) ($plan->getTrialPrice() ?? '0.00');
            $trialCents    = Money::toMinorUnits($trialPriceRaw * $fxRate, $currency);

            if ($trialDays !== null && $trialCents > 0) {
                $this->stripe->createInvoiceItem(
                    $customer['id'],
                    $trialCents,
                    strtolower($currency),
                    'Trial: ' . $plan->getName(),
                );
            }

            $discountCents = 0;
            if ($discount > 0.0 && $duration === 'once') {
                $discountCents = Money::toMinorUnits($discount * $fxRate, $currency);
                if ($discountCents > 0 && $interval !== null) {
                    $this->stripe->createInvoiceItem(
                        $customer['id'],
                        -$discountCents,
                        strtolower($currency),
                        'Coupon discount: ' . $couponCode,
                    );
                }
            }

            $session = $this->stripe->createCheckoutSession(
                $customer['id'],
                $planPriceCents,
                strtolower($currency),
                $interval,
                $trialDays,
                $appUrl . $this->membershipPrefix() . '/stripe-return?session_id={CHECKOUT_SESSION_ID}',
                $appUrl . $this->membershipPrefix() . '/cancel',
                $planId,
                (int) $user['id'],
                $couponCode,
                $discountCents,
            );

            $this->session->set('stripe_pending_plan_id', $planId);
            $this->session->set('stripe_pending_session_id', $session['id']);

            return $response->withHeader('Location', $session['url'])->withStatus(302);
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->providerError('Stripe checkout', $e));
            return $response->withHeader('Location', $this->membershipPrefix() . '/checkout/' . $planId)->withStatus(302);
        }
    }

    private function createPayPalSubscription(Request $request, Response $response, MembershipPlan $plan, Subscriber $subscriber, array $user, float $discount = 0.0, string $duration = 'once', string $couponCode = ''): Response
    {
        $planId = $plan->getId();
        $appUrl = __require_app_url();

        try {
            $currency       = $this->orderCurrency();
            $fxRate         = $this->orderFxRate();

            $basePrice      = (float) $plan->getPrice();
            $priceToCharge  = $basePrice;

            if ($discount > 0.0 && $duration === 'forever') {
                $priceToCharge = max(0.0, $basePrice - $discount);
            }

            $convertedPrice = round($priceToCharge * $fxRate, 2);

            if ($plan->getInterval() === 'one_time') {
                $orderNumber = 'SUB-PAY-' . strtoupper(bin2hex(random_bytes(8)));
                $billing     = [
                    'name'  => $user['username'] ?? '',
                    'email' => $user['email']    ?? '',
                ];
                $order = new Order($orderNumber, $billing, (int) $user['id']);

                $oneTimePrice = $basePrice;
                if ($discount > 0.0) {
                    $oneTimePrice = max(0.0, $basePrice - $discount);
                }
                $convertedOneTime = round($oneTimePrice * $fxRate, 2);

                $order->setTotal((float) $convertedOneTime);
                $order->setCurrency($currency);

                $payment = $this->paypal->createPayment(
                    $order,
                    $appUrl . $this->membershipPrefix() . '/paypal-return',
                    $appUrl . $this->membershipPrefix() . '/cancel'
                );

                // Persist BEFORE redirecting: PayPal's webhook frequently beats
                // the browser return; without a row the captured payment could
                // not be reconciled to a membership.
                $this->subscriptionService->createPendingLifetimeOrder(
                    (int) $user['id'],
                    $plan,
                    'paypal',
                    $orderNumber,
                    (string) $payment['payment_id'],
                    $convertedOneTime,
                    $currency,
                    $billing,
                    $discount > 0.0 ? $couponCode : '',
                    round($discount * $fxRate, 2),
                );

                $this->session->set('paypal_pending_plan_id', $planId);
                $this->session->set('paypal_pending_payment_id', (string) $payment['payment_id']);
                $this->session->set('paypal_pending_order_number', $orderNumber);
                $this->session->set('paypal_pending_agreement_token', null);

                return $response->withHeader('Location', $payment['redirect_url'])->withStatus(302);
            }

            // The setup fee is what PayPal collects on approval; regular billing
            // begins at the agreement's start date. A TRIAL cycle on top of that
            // date would delay the first regular charge by a second trial.
            $trialDays     = $plan->getTrialDays();
            $trialPrice    = round((float) ($plan->getTrialPrice() ?? '0.00') * $fxRate, 2);
            $setupFee      = $trialDays > 0 ? $trialPrice : $convertedPrice;
            $discountDays  = 0;
            $discountPrice = null;

            if ($discount > 0.0 && $duration === 'once') {
                $firstPrice = round(max(0.0, $basePrice - $discount) * $fxRate, 2);
                if ($trialDays > 0) {
                    // The first period after the trial is the discounted one.
                    $discountPrice = $firstPrice;
                    $discountDays  = match ($plan->getInterval()) {
                        'daily'  => 1,
                        'weekly' => 7,
                        'yearly' => 365,
                        default  => 30, // monthly
                    };
                } else {
                    $setupFee = $firstPrice;
                }
            }

            // The return handler records exactly what the execution charged.
            $this->session->set('membership_setup_fee_' . $planId, $setupFee);
            $this->session->set('membership_charge_currency_' . $planId, $currency);

            $billingPlan = $this->paypal->createBillingPlan(
                $plan->getName(),
                $plan->getDescription() ?? $plan->getName(),
                $convertedPrice,
                $currency,
                $plan->getInterval(),
                $appUrl . $this->membershipPrefix() . '/paypal-return',
                $appUrl . $this->membershipPrefix() . '/cancel',
                $discountDays,
                $discountPrice,
                $setupFee
            );

            $intervalInc = match ($plan->getInterval()) {
                'daily'  => 'day',
                'weekly' => 'week',
                'yearly' => 'year',
                default  => 'month',
            };

            $agreementStartDate = $trialDays > 0
                ? (new \DateTimeImmutable('+' . $trialDays . ' days'))->format('c')
                : (new \DateTimeImmutable('+1 ' . $intervalInc))->format('c');

            $agreement = $this->paypal->createBillingAgreement(
                $billingPlan['id'],
                $appUrl . $this->membershipPrefix() . '/paypal-return',
                $appUrl . $this->membershipPrefix() . '/cancel',
                $agreementStartDate,
            );

            $this->session->set('paypal_pending_plan_id', $planId);
            $this->session->set('paypal_pending_agreement_token', (string) ($agreement['agreement_id'] ?? ''));

            return $response->withHeader('Location', $agreement['redirect_url'])->withStatus(302);
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->providerError('PayPal setup', $e));
            return $response->withHeader('Location', $this->membershipPrefix() . '/checkout/' . $planId)->withStatus(302);
        }
    }

    private function orderCurrency(): string
    {
        $default         = strtoupper($this->settings->get('currency', 'USD') ?? 'USD');
        $sessionCurrency = strtoupper($this->session->get('selected_currency', '') ?? '');
        if ($sessionCurrency === '' || $sessionCurrency === $default) {
            return $default;
        }

        $allowedRaw = $this->settings->get('allowed_currencies', '') ?? '';
        $blockedRaw = $this->settings->get('blocked_currencies', '') ?? '';
        $allowed    = array_filter(array_map('strtoupper', array_map('trim', explode(',', $allowedRaw))));
        $blocked    = array_filter(array_map('strtoupper', array_map('trim', explode(',', $blockedRaw))));

        $ok = in_array($sessionCurrency, array_values($allowed), true)
            && !in_array($sessionCurrency, array_values($blocked), true)
            && $this->exchangeRates !== null
            && $this->exchangeRates->hasRate($default, $sessionCurrency);

        return $ok ? $sessionCurrency : $default;
    }

    private function currencySymbol(string $currency): string
    {
        $code = strtoupper(trim($currency));
        if ($code !== '') {
            $refData = require dirname(__DIR__, 3) . '/config/reference-data.php';
            foreach (($refData['currencies'] ?? []) as $entry) {
                if (strtoupper((string) ($entry['code'] ?? '')) === $code) {
                    $symbol = (string) ($entry['symbol'] ?? '');
                    if ($symbol !== '') {
                        return $symbol;
                    }
                }
            }
        }

        $custom = trim((string) ($this->settings->get('shop_currency_symbol', '') ?? ''));

        return $custom !== '' ? $custom : ($code !== '' ? $code . ' ' : '');
    }

    /** Plan price after the coupon of this checkout, as a decimal string. */
    private function formatPlanPrice(MembershipPlan $plan, int $planId, string $currency): string
    {
        $discount = (float) ($this->session->get('membership_discount_amount_' . $planId, 0.0) ?? 0.0);
        $price    = max(0.0, (float) $plan->getPrice() - $discount);

        return Money::formatForApi($price * $this->fxRateFor($currency), $currency);
    }

    /**
     * The session id comes from the query string: an older or foreign paid
     * session must not unlock the plan that is pending right now.
     *
     * @param array<string, mixed> $session
     */
    private function assertOwnStripeSession(array $session, string $sessionId, int $planId, int $userId): void
    {
        $expected = (string) ($this->session->get('stripe_pending_session_id') ?? '');
        $metadata = is_array($session['metadata'] ?? null) ? $session['metadata'] : [];

        if (($expected !== '' && !hash_equals($expected, $sessionId))
            || (int) ($metadata['plan_id'] ?? $planId) !== $planId
            || (int) ($metadata['user_id'] ?? $userId) !== $userId
        ) {
            throw new \RuntimeException('The payment does not belong to this checkout.');
        }
    }

    /** Provider messages can quote keys and account data: log them, show a neutral text. */
    private function providerError(string $context, \Throwable $e): string
    {
        error_log('[Membership] ' . $context . ' failed: ' . $e->getMessage());

        return __('Something went wrong on our end. Please try again later.');
    }

    private function orderFxRate(): float
    {
        return $this->fxRateFor($this->orderCurrency());
    }

    private function fxRateFor(string $currentCurrency): float
    {
        $defaultCurrency = strtoupper($this->settings->get('currency', 'USD') ?? 'USD');
        $currentCurrency = strtoupper($currentCurrency);
        if ($currentCurrency === $defaultCurrency) {
            return 1.0;
        }
        if ($this->exchangeRates === null || !$this->exchangeRates->hasRate($defaultCurrency, $currentCurrency)) {
            throw new \RuntimeException('Exchange rate unavailable for ' . $currentCurrency . '.');
        }

        return $this->exchangeRates->getRate($defaultCurrency, $currentCurrency);
    }

    private function sendSubscriptionMail(
        string $type,
        int $userId,
        string $planName,
        ?string $expiresAt = null,
        ?string $amount = null,
        ?string $trialEndsAt = null,
    ): void {
        $user = $this->fetchUser($userId);
        if ($user === null) {
            return;
        }

        $currency       = $this->orderCurrency();
        $currencySymbol = $this->currencySymbol($currency);
        $userEntity     = $this->users->findById($userId);
        $locale         = $userEntity ? $userEntity->getLocale() : 'en';

        $context = [
            'plan_name'       => $planName,
            'name'            => $user['username'] ?? '',
            'expires_at'      => $expiresAt,
            'trial_ends_at'   => $trialEndsAt,
            'amount'          => $amount,
            'currency_symbol' => $currencySymbol,
            'currency'        => $currency,
            'membership_url'  => $this->membershipUrl($locale),
        ];

        $template = match ($type) {
            'cancelled'     => 'mail/subscription-cancelled',
            'trial_started' => 'mail/subscription-trial',
            default         => 'mail/subscription-welcome',
        };
        $subject = match ($type) {
            'cancelled'     => 'Your subscription has been cancelled',
            'trial_started' => __('Your free trial has started'),
            default         => 'Your subscription is active!',
        };

        try {
            $this->mailer->sendTemplate(
                $user['email'],
                $this->mailer->getTranslator()->get($subject, [], $locale),
                $template,
                $context,
                locale: $locale,
                recipientType: 'customer'
            );
        } catch (\Throwable $e) {
            error_log('Failed to send subscription mail: ' . $e->getMessage());
        }

        $adminEmail = $this->settings->get('site_email', '');
        if ($adminEmail !== '') {
            try {
                $adminLocale  = $this->settings->get('locale', 'en');
                $adminSubject = $type === 'cancelled'
                    ? $this->mailer->getTranslator()->get('[:plan] User cancelled subscription', [':plan' => $planName], $adminLocale)
                    : $this->mailer->getTranslator()->get('[:plan] New subscription started', [':plan' => $planName], $adminLocale);
                $this->mailer->sendTemplate($adminEmail, $adminSubject, $template, $context, locale: $adminLocale, recipientType: 'admin');
            } catch (\Throwable $e) {
                error_log('Failed to send admin subscription mail: ' . $e->getMessage());
            }
        }
    }

    private function accountPrefix(): string
    {
        return '/' . ltrim($this->settings->get('routing_account_prefix', '/account'), '/') ?: '/account';
    }

    private function membershipPrefix(): string
    {
        return '/' . ltrim($this->settings->get('routing_membership_prefix', '/membership'), '/') ?: '/membership';
    }

    private function loginUrl(): string
    {
        $prefix = trim((string) ($this->settings->get('routing_login_prefix', '/login') ?? '/login'));

        return site_url('/' . ltrim($prefix !== '' ? $prefix : '/login', '/'));
    }

    private function membershipUrl(string $locale): string
    {
        return absolute_url($this->membershipPrefix(), [], ['lang' => $locale]);
    }

    private function fetchUser(int $userId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT id, email, name AS username FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
            [$userId],
        );
        return $row !== false ? $row : null;
    }

    public function applyCoupon(Request $request, Response $response): Response
    {
        $body   = (array) json_decode((string) $request->getBody(), true);
        $code   = strtoupper(trim(is_string($body['code'] ?? null) ? $body['code'] : ''));
        $planId = (int) ($body['plan_id'] ?? 0);

        $plan = $this->plans->findById($planId);
        if ($plan === null || !$plan->isActive()) {
            return $this->jsonResponse($response, ['valid' => false, 'message' => 'Plan not found.']);
        }

        if ($code === '') {
            return $this->jsonResponse($response, ['valid' => false, 'message' => 'Please enter a coupon code.']);
        }

        if ($this->coupons === null) {
            return $this->jsonResponse($response, ['valid' => false, 'message' => 'Coupon system not configured.']);
        }

        $result = $this->validatePlanCoupon($code, $planId);
        if (!$result['valid']) {
            return $this->jsonResponse($response, ['valid' => false, 'message' => $result['error']]);
        }
        $coupon = $result['coupon'];

        // Max uses per email check
        $userId = $this->session->get('user_id');
        if ($coupon->getMaxUsesPerEmail() > 0 && $userId !== null) {
            $user = $this->users->findById((int) $userId);
            if ($user !== null) {
                $emailUses = $this->countCouponUsesForEmail($coupon->getCode(), (string) $user->getEmail());
                if ($emailUses >= $coupon->getMaxUsesPerEmail()) {
                    return $this->jsonResponse($response, ['valid' => false, 'message' => 'You have already reached the maximum usage limit for this coupon.']);
                }
            }
        }

        // Email restriction check
        if ($coupon->isOnlyUsers() && $userId === null) {
            return $this->jsonResponse($response, ['valid' => false, 'message' => 'This coupon requires you to be logged in.']);
        }

        $allowedEmails = $coupon->getAllowedEmails();
        if (!empty($allowedEmails)) {
            if ($userId === null) {
                return $this->jsonResponse($response, ['valid' => false, 'message' => 'This coupon is restricted. Please log in first.']);
            }
            $user = $this->users->findById((int) $userId);
            if ($user === null || $user->getEmailVerifiedAt() === null
                               || !in_array(strtolower((string) $user->getEmail()), $allowedEmails, true)
            ) {
                return $this->jsonResponse($response, ['valid' => false, 'message' => 'This coupon is not valid for your email address.']);
            }
        }

        // Calculate discount
        $basePrice  = (float) $plan->getPrice();
        $discount   = $coupon->calculateDiscount($basePrice);
        $finalPrice = max(0.0, $basePrice - $discount);

        return $this->jsonResponse($response, [
            'valid'       => true,
            'code'        => $coupon->getCode(),
            'discount'    => $discount,
            'final_price' => $finalPrice,
            'duration'    => $coupon->getMembershipDuration(),
            'message'     => 'Coupon applied successfully!',
        ]);
    }

    private function jsonResponse(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }

    private function policyLinks(): array
    {
        $base  = __require_app_url();
        $keys  = ['returns' => 'policy_page_returns', 'privacy' => 'policy_page_privacy', 'terms' => 'policy_page_terms'];
        $links = [];
        foreach ($keys as $label => $settingKey) {
            $slug = trim($this->settings->get($settingKey, '') ?? '');
            if ($slug !== '') {
                $links[$label] = $base . '/' . $slug;
            }
        }
        return $links;
    }

    private function countCouponUsesForEmail(string $code, string $email): int
    {
        if ($this->coupons !== null) {
            return $this->coupons->countUsesByEmail($code, $email);
        }
        return 0;
    }

    /** @return array{valid: bool, coupon: Coupon|null, error: string|null} */
    private function validatePlanCoupon(string $code, int $planId): array
    {
        if ($this->couponValidator !== null) {
            return $this->couponValidator->validateForPlan($code, $planId);
        }

        $code = strtoupper(trim($code));
        if ($code === '') {
            return ['valid' => false, 'coupon' => null, 'error' => 'Please enter a coupon code.'];
        }
        if ($this->coupons === null) {
            return ['valid' => false, 'coupon' => null, 'error' => 'Coupon system not configured.'];
        }

        $coupon = $this->coupons->findByCode($code);
        if ($coupon === null || !$coupon->isValid()) {
            return ['valid' => false, 'coupon' => null, 'error' => 'Invalid or expired coupon code.'];
        }
        if ($coupon->getTargetType() !== 'membership') {
            return ['valid' => false, 'coupon' => null, 'error' => 'This coupon is only valid for shop products.'];
        }

        $allowedPlans = $coupon->getAllowedMembershipIds();
        if (!empty($allowedPlans) && !in_array($planId, $allowedPlans, true)) {
            return ['valid' => false, 'coupon' => null, 'error' => 'This coupon is not valid for this plan.'];
        }

        $blockedPlans = $coupon->getBlockedMembershipIds();
        if (!empty($blockedPlans) && in_array($planId, $blockedPlans, true)) {
            return ['valid' => false, 'coupon' => null, 'error' => 'This coupon cannot be used with this plan.'];
        }

        return ['valid' => true, 'coupon' => $coupon, 'error' => null];
    }

    /**
     * Stamp coupon metadata on a recorded subscription order exactly once and count the use.
     * Safe against the webhook path doing the same concurrently.
     */
    private function stampMembershipCoupon(int $orderId, int $planId, string $currency): void
    {
        $couponCode = $this->session->get('membership_coupon_code_' . $planId);
        if (!$couponCode || $this->coupons === null) {
            return;
        }

        $alreadyStamped = $this->db->fetchOne(
            'SELECT coupon_code FROM ' . VL_DB_PREFIX . 'orders WHERE id = ?',
            [$orderId],
        );
        if (!empty($alreadyStamped)) {
            return;
        }

        $discountAmount = (float) ($this->session->get('membership_discount_amount_' . $planId, 0.0));
        $converted      = round($discountAmount * $this->fxRateFor($currency), Money::isZeroDecimal($currency) ? 0 : 2);

        $stamped = $this->db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'orders SET coupon_code = ?, discount = ?, subtotal = total + ?'
            . " WHERE id = ? AND (coupon_code IS NULL OR coupon_code = '')",
            [$couponCode, $converted, $converted, $orderId],
        );
        if ($stamped === 0) {
            return;
        }

        $cEntity = $this->coupons->findByCode((string) $couponCode);
        if ($cEntity !== null && !$this->coupons->incrementUsesIfAvailable((int) $cEntity->getId())) {
            error_log('[Membership] Coupon usage limit reached during stamping: ' . $couponCode);
        }
        (new CouponHoldStore($this->db))->release((string) $couponCode, (int) $this->session->get('user_id'));
    }

    /** Anybody can type a foreign address into the profile. */
    private function hasConfirmedEmail(int $userId): bool
    {
        return $this->users->findById($userId)?->getEmailVerifiedAt() !== null;
    }

    private function holdCoupon(Coupon $coupon, int $userId, string $gateway): bool
    {
        return (new CouponHoldStore($this->db))->hold(
            $coupon,
            $userId,
            $gateway === 'paypal' ? CouponHoldStore::PAYPAL_SECONDS : CouponHoldStore::STRIPE_SECONDS,
        );
    }

    private function clearMembershipCouponSession(int $planId): void
    {
        $this->session->set('membership_coupon_code_' . $planId, null);
        $this->session->set('membership_discount_amount_' . $planId, null);
        $this->session->set('membership_coupon_duration_' . $planId, null);
        $this->session->set('membership_trial_days_' . $planId, null);
        $this->session->set('membership_setup_fee_' . $planId, null);
        $this->session->set('membership_charge_currency_' . $planId, null);
    }

    private function couponRedirectError(Response $response, int $planId, string $message): Response
    {
        $this->session->flash('error', $message);
        return $response
            ->withHeader('Location', $this->membershipPrefix() . '/checkout/' . $planId)
            ->withStatus(302);
    }
}
