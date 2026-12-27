<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Payment;

use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Port\PaymentGatewayInterface;

/**
 * PayPal gateway — uses Orders v2 REST API.
 *
 * Settings from settings (payment group):
 *   paypal_client_id, paypal_client_secret, paypal_sandbox (1|0)
 */
final class PayPalGateway implements PaymentGatewayInterface
{
    /** Currencies PayPal rejects with decimals, on top of the zero-decimal ones. */
    private const array WHOLE_UNIT_CURRENCIES = ['HUF', 'TWD'];

    private string $baseUrl;

    private ?string $accessToken = null;

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        bool $sandbox = true,
        private readonly string $returnUrl = '',
        private readonly string $cancelUrl = '',
        private readonly string $webhookId = '',
        /** @var null|\Closure(string, string, array<string>, ?string, int): array<string, mixed> $http */
        private readonly ?\Closure $http = null,
    ) {
        $this->baseUrl = PaymentApiUrls::fromFile()->paypalBase($sandbox);
    }

    /**
     * @param string[] $headers
     * @return array{ok: bool, status: int, body: string, headers: string, error: string}
     */
    private function send(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 15): array
    {
        if ($this->http !== null) {
            return ($this->http)($method, $url, $headers, $body, $timeout);
        }

        return HttpTransport::request($method, $url, $headers, $body, $timeout);
    }

    public function getName(): string
    {
        return 'paypal';
    }

    public function createPayment(Order $order, string $returnUrl = '', string $cancelUrl = ''): array
    {
        $token = $this->getAccessToken();

        $payload = [
            'intent'         => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $order->getOrderNumber(),
                'custom_id'    => $order->getOrderNumber(),
                'amount'       => [
                    'currency_code' => strtoupper($order->getCurrency()),
                    'value'         => self::formatAmount((float) $order->getTotal(), $order->getCurrency()),
                ],
            ]],
            'application_context' => [
                'return_url' => $returnUrl ?: $this->returnUrl,
                'cancel_url' => $cancelUrl ?: $this->cancelUrl,
            ],
        ];

        $http = $this->send(
            'POST',
            $this->baseUrl . '/v2/checkout/orders',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            (string) json_encode($payload),
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('PayPal HTTP error: ' . $http['error']);
        }
        $result = json_decode($http['body'], true);

        if (!is_array($result) || empty($result['id'])) {
            $detail = $result['message'] ?? 'Unknown PayPal error';
            if (!empty($result['details'][0]['issue'])) {
                $detail .= ' (' . $result['details'][0]['issue'];
                if (!empty($result['details'][0]['description'])) {
                    $detail .= ': ' . $result['details'][0]['description'];
                }
                $detail .= ')';
            } elseif (!empty($result['error_description'])) {
                $detail .= ': ' . $result['error_description'];
            }
            throw new \RuntimeException('PayPal create order failed: ' . $detail);
        }

        $approveUrl = '';
        foreach ($result['links'] ?? [] as $link) {
            if ($link['rel'] === 'approve') {
                $approveUrl = $link['href'];
                break;
            }
        }

        return [
            'redirect_url' => $approveUrl,
            'payment_id'   => $result['id'] ?? '',
        ];
    }

    public function verifyPayment(string $paymentId): array
    {
        $token = $this->getAccessToken();

        // Capture the order
        $http = $this->send(
            'POST',
            $this->baseUrl . '/v2/checkout/orders/' . rawurlencode($paymentId) . '/capture',
            [
                'Prefer: return=representation',
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            '{}',
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('PayPal capture HTTP error: ' . $http['error']);
        }
        $result = json_decode($http['body'], true);

        return self::paymentFromOrder(is_array($result) ? $result : [], $paymentId);
    }

    /**
     * An order is COMPLETED as soon as its capture was created, but the money
     * only arrived when the capture itself is COMPLETED (eChecks and reviews
     * stay PENDING, declined captures keep the order COMPLETED).
     *
     * @param array<string, mixed> $order
     * @return array{status: string, transaction_id: string, order_number?: string, amount?: int, currency?: string}
     */
    private static function paymentFromOrder(array $order, string $fallbackId): array
    {
        $unit    = $order['purchase_units'][0]        ?? [];
        $capture = $unit['payments']['captures'][0]   ?? [];
        $paid    = strtoupper((string) ($order['status'] ?? ''))        === 'COMPLETED'
            && strtoupper((string) ($capture['status'] ?? 'COMPLETED')) === 'COMPLETED';

        $payment = [
            'status'         => $paid ? 'paid' : 'pending',
            'transaction_id' => (string) ($capture['id'] ?? $fallbackId),
        ];
        if (!empty($unit['reference_id']) && $unit['reference_id'] !== 'default') {
            $payment['order_number'] = (string) $unit['reference_id'];
        }

        return $payment + self::amountFacts($capture['amount'] ?? null);
    }

    /** @return array{amount?: int, currency?: string} */
    private static function amountFacts(mixed $amount): array
    {
        $currency = is_array($amount) ? strtoupper((string) ($amount['currency_code'] ?? '')) : '';
        if ($currency === '' || !is_numeric($amount['value'] ?? null)) {
            return [];
        }

        return [
            'amount'   => Money::toMinorUnits((float) $amount['value'], $currency),
            'currency' => $currency,
        ];
    }

    private static function formatAmount(float $amount, string $currency): string
    {
        $currency = strtoupper($currency);

        return in_array($currency, self::WHOLE_UNIT_CURRENCIES, true)
            ? (string) (int) round(max(0.0, $amount))
            : Money::formatForApi($amount, $currency);
    }

    /**
     * Fetch a PayPal order's status WITHOUT capturing. Used as an idempotent
     * fallback when a webhook already captured the order before the browser
     * returned (capture would throw ORDER_ALREADY_CAPTURED).
     *
     * @return array{status: string, transaction_id: string, order_number?: string, amount?: int, currency?: string}|null
     *         null on any failure
     */
    public function getOrderStatus(string $paypalOrderId): ?array
    {
        if ($paypalOrderId === '') {
            return null;
        }

        try {
            $token = $this->getAccessToken();
        } catch (\Throwable) {
            return null;
        }

        $http = $this->send(
            'GET',
            $this->baseUrl . '/v2/checkout/orders/' . rawurlencode($paypalOrderId),
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            '',
            15,
        );
        if (!$http['ok']) {
            return null;
        }

        $result = json_decode($http['body'], true);
        if (!is_array($result)) {
            return null;
        }

        return self::paymentFromOrder($result, $paypalOrderId);
    }

    /**
     * Refund a captured PayPal payment.
     *
     * @return array{status:string,refund_id:string}
     */
    public function refundCapture(string $captureId, float $amount, string $currency, string $note = ''): array
    {
        if ($captureId === '') {
            throw new \RuntimeException('PayPal capture transaction ID is missing.');
        }

        $token = $this->getAccessToken();

        $payload = [
            'amount' => [
                'value'         => self::formatAmount($amount, $currency),
                'currency_code' => strtoupper($currency),
            ],
        ];
        if ($note !== '') {
            $payload['note_to_payer'] = mb_substr($note, 0, 255);
        }

        $http = $this->send(
            'POST',
            $this->baseUrl . '/v2/payments/captures/' . rawurlencode($captureId) . '/refund',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            (string) json_encode($payload),
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('PayPal refund HTTP error: ' . $http['error']);
        }

        $result = json_decode($http['body'], true);
        if (!is_array($result)) {
            throw new \RuntimeException('PayPal refund failed: invalid response.');
        }

        $status = strtoupper((string) ($result['status'] ?? ''));
        if (!in_array($status, ['COMPLETED', 'PENDING'], true)) {
            $detail = (string) ($result['message'] ?? 'Unknown PayPal refund error');
            if (!empty($result['details'][0]['description'])) {
                $detail .= ': ' . $result['details'][0]['description'];
            }
            throw new \RuntimeException('PayPal refund failed: ' . $detail);
        }

        return [
            'status'    => strtolower($status),
            'refund_id' => (string) ($result['id'] ?? ''),
        ];
    }

    /**
     * Refund one charge of a billing agreement.
     *
     * Agreement charges are "sales", which the capture endpoint does not know.
     * Renewal orders store the sale id ("charge:<sale>"); signup orders only
     * know the agreement, so their charge is looked up by amount and time.
     *
     * $alreadyRefunded separates a second refund of the same amount from the
     * repetition of one whose answer got lost: PayPal pays the latter once.
     *
     * @return array{status:string,refund_id:string}
     */
    public function refundAgreementPayment(
        string $reference,
        string $agreementId,
        float $orderTotal,
        ?\DateTimeImmutable $paidAt,
        float $amount,
        string $currency,
        string $note = '',
        float $alreadyRefunded = 0.0,
    ): array {
        if ($amount <= 0.0) {
            throw new \RuntimeException('PayPal refund amount must be greater than zero.');
        }

        $token  = $this->getAccessToken();
        $saleId = str_starts_with($reference, 'charge:') ? substr($reference, 7) : '';
        // Older renewal orders may hold a webhook event id (WH-…) instead.
        if (preg_match('/^[A-Z0-9]{17}$/', $saleId) !== 1) {
            $saleId = $this->findAgreementSale($token, $agreementId, $orderTotal, $currency, $paidAt);
        }

        $payload = ['amount' => [
            'total'    => self::formatAmount($amount, $currency),
            'currency' => strtoupper($currency),
        ]];
        if ($note !== '') {
            $payload['description'] = mb_substr($note, 0, 127);
        }

        $http = $this->send(
            'POST',
            $this->baseUrl . '/v1/payments/sale/' . rawurlencode($saleId) . '/refund',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
                'PayPal-Request-Id: refund-' . $saleId . '-' . $payload['amount']['total']
                    . '-' . self::formatAmount($alreadyRefunded, $currency),
            ],
            (string) json_encode($payload),
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('PayPal refund HTTP error: ' . $http['error']);
        }

        $result = json_decode($http['body'], true);
        $state  = is_array($result) ? strtolower((string) ($result['state'] ?? '')) : '';
        if ($http['status'] >= 400 || !in_array($state, ['completed', 'pending'], true)) {
            $detail = is_array($result) ? (string) ($result['message'] ?? '') : '';
            throw new \RuntimeException('PayPal refund failed: ' . ($detail !== '' ? $detail : 'HTTP ' . $http['status']));
        }

        return ['status' => $state, 'refund_id' => (string) ($result['id'] ?? '')];
    }

    /** The settled charge with the order's amount that lies closest to its payment date. */
    private function findAgreementSale(
        string $token,
        string $agreementId,
        float $total,
        string $currency,
        ?\DateTimeImmutable $paidAt,
    ): string {
        if ($agreementId === '' || $paidAt === null) {
            throw new \RuntimeException('PayPal agreement or payment date is missing on this order.');
        }

        $http = $this->send(
            'GET',
            $this->baseUrl . '/v1/payments/billing-agreements/' . rawurlencode($agreementId) . '/transactions?' . http_build_query([
                'start_date' => $paidAt->modify('-3 days')->format('Y-m-d'),
                'end_date'   => $paidAt->modify('+4 days')->format('Y-m-d'),
            ]),
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            '',
            15,
        );
        $result = $http['ok'] && $http['status'] < 400 ? json_decode($http['body'], true) : null;
        if (!is_array($result)) {
            throw new \RuntimeException('PayPal agreement transactions could not be read.');
        }

        $expected = Money::toMinorUnits($total, $currency);
        $saleId   = '';
        $distance = PHP_INT_MAX;
        foreach ((array) ($result['agreement_transaction_list'] ?? []) as $charge) {
            $value = $charge['amount']['value'] ?? null;
            $time  = strtotime((string) ($charge['time_stamp'] ?? ''));
            if (!in_array(strtolower((string) ($charge['status'] ?? '')), ['completed', 'partially_refunded'], true)
                || strtoupper((string) ($charge['amount']['currency'] ?? '')) !== strtoupper($currency)
                || !is_numeric($value)
                || Money::toMinorUnits((float) $value, $currency) !== $expected
                || $time                                          === false
            ) {
                continue;
            }
            if (abs($time - $paidAt->getTimestamp()) < $distance) {
                $distance = abs($time - $paidAt->getTimestamp());
                $saleId   = (string) ($charge['transaction_id'] ?? '');
            }
        }

        if ($saleId === '') {
            throw new \RuntimeException('No matching PayPal payment was found for this order.');
        }

        return $saleId;
    }

    /**
     * Create a billing plan (subscription plan).
     *
     * @return array{id:string}
     */
    public function createBillingPlan(string $name, string $description, float $price, string $currency, string $interval = 'monthly', string $returnUrl = '', string $cancelUrl = '', int $trialDays = 0, ?float $trialPrice = null, ?float $setupFee = null): array
    {
        $token = $this->getAccessToken();

        $intervalMap = [
            'daily'   => 'DAY',
            'day'     => 'DAY',
            'weekly'  => 'WEEK',
            'week'    => 'WEEK',
            'monthly' => 'MONTH',
            'month'   => 'MONTH',
            'yearly'  => 'YEAR',
            'year'    => 'YEAR',
        ];
        $paypalInterval = $intervalMap[$interval] ?? 'MONTH';

        $definitions = [];

        if ($trialDays > 0) {
            $definitions[] = [
                'name'                 => $name . ' Trial',
                'type'                 => 'TRIAL',
                'frequency_interval'   => (string) $trialDays,
                'frequency'            => 'DAY',
                'cycles'               => '1',
                'amount'               => [
                    'currency' => strtoupper($currency),
                    'value'    => self::formatAmount($trialPrice ?? 0.0, $currency),
                ],
            ];
        }

        $definitions[] = [
            'name'                 => $name . ' Payment',
            'type'                 => 'REGULAR',
            'frequency_interval'   => '1',
            'frequency'            => $paypalInterval,
            'cycles'               => '0',
            'amount'               => [
                'currency' => strtoupper($currency),
                'value'    => self::formatAmount($price, $currency),
            ],
        ];

        $effectiveSetupFee = $setupFee ?? ($trialDays > 0 ? 0.0 : $price);

        $payload = [
            'name'                 => $name,
            'description'          => $description,
            'type'                 => 'INFINITE',
            'payment_definitions'  => $definitions,
            'merchant_preferences' => [
                'setup_fee'             => [
                    'currency' => strtoupper($currency),
                    'value'    => self::formatAmount($effectiveSetupFee, $currency),
                ],
                'return_url'                 => $returnUrl ?: $this->returnUrl,
                'cancel_url'                 => $cancelUrl ?: $this->cancelUrl,
                'auto_bill_amount'           => 'YES',
                'initial_fail_amount_action' => 'CANCEL',
                'max_fail_attempts'          => '3',
            ],
        ];

        $http = $this->send(
            'POST',
            $this->baseUrl . '/v1/payments/billing-plans',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            (string) json_encode($payload),
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('PayPal billing plan error: ' . $http['error']);
        }
        $result = json_decode($http['body'], true);
        if (!is_array($result) || empty($result['id'])) {
            $detail = is_array($result) ? ($result['message'] ?? '') : '';
            if ($detail === '' && !empty($result['details'][0]['issue'])) {
                $detail = $result['details'][0]['issue'];
                if (!empty($result['details'][0]['description'])) {
                    $detail .= ': ' . $result['details'][0]['description'];
                }
            }
            if ($detail === '' && !empty($result['name'])) {
                $detail = $result['name'];
            }
            throw new \RuntimeException('PayPal billing plan creation failed: ' . ($detail ?: 'HTTP ' . $http['status']));
        }

        // Activate the plan
        $this->apiPatch($this->baseUrl . '/v1/payments/billing-plans/' . $result['id'], $token, [
            ['op' => 'replace', 'path' => '/state', 'value' => 'ACTIVE'],
        ]);

        return ['id' => $result['id']];
    }

    /**
     * Create a billing agreement (subscription) from a billing plan.
     *
     * @return array{redirect_url:string,agreement_id:string}
     */
    public function createBillingAgreement(string $planId, string $returnUrl = '', string $cancelUrl = '', ?string $startDate = null): array
    {
        $token = $this->getAccessToken();

        if ($startDate === null) {
            $startDate = (new \DateTimeImmutable('+1 day'))->format('c');
        }

        $payload = [
            'name'          => 'Membership Subscription',
            'description'   => 'Recurring membership payment',
            'start_date'    => $startDate,
            'plan'          => ['id' => $planId],
            'payer'         => ['payment_method' => 'paypal'],
        ];

        $http = $this->send(
            'POST',
            $this->baseUrl . '/v1/payments/billing-agreements',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            (string) json_encode($payload),
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('PayPal billing agreement error: ' . $http['error']);
        }

        $result = json_decode($http['body'], true);
        if (!is_array($result)) {
            throw new \RuntimeException('PayPal billing agreement creation failed: invalid response (HTTP ' . $http['status'] . ')');
        }

        // Try top-level id first, then extract from links.self URL
        $agreementId = $result['id'] ?? '';
        if ($agreementId === '') {
            foreach ($result['links'] ?? [] as $link) {
                if ($link['rel'] === 'self' && !empty($link['href'])) {
                    $parts       = explode('/', rtrim($link['href'], '/'));
                    $agreementId = end($parts);
                    break;
                }
            }
        }
        // Also try execute link
        if ($agreementId === '') {
            foreach ($result['links'] ?? [] as $link) {
                if ($link['rel'] === 'execute' && !empty($link['href'])) {
                    $parts       = explode('/', rtrim($link['href'], '/'));
                    $agreementId = end($parts);
                    break;
                }
            }
        }

        if ($agreementId === '') {
            throw new \RuntimeException('PayPal billing agreement creation failed: no agreement ID in response (HTTP ' . $http['status'] . ')');
        }

        $approveUrl = '';
        foreach ($result['links'] ?? [] as $link) {
            if ($link['rel'] === 'approval_url') {
                $approveUrl = $link['href'];
                break;
            }
        }

        return [
            'redirect_url'  => $approveUrl,
            'agreement_id'  => $agreementId,
        ];
    }

    /**
     * Cancel a billing agreement (subscription).
     */
    public function cancelBillingAgreement(string $agreementId): void
    {
        $token   = $this->getAccessToken();
        $payload = ['note' => 'Subscription cancelled by user.'];

        $http = $this->send(
            'POST',
            $this->baseUrl . '/v1/payments/billing-agreements/' . rawurlencode($agreementId) . '/cancel',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            (string) json_encode($payload),
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('PayPal cancel billing agreement HTTP error: ' . $http['error']);
        }

        // Cancel returns an empty 204 on success. An error is only harmless
        // when the agreement cannot charge any more.
        if ($http['status'] >= 400) {
            $state = strtolower((string) ($this->getBillingAgreementStatus($agreementId)['state'] ?? ''));
            if (!in_array($state, ['cancelled', 'canceled', 'expired'], true)) {
                throw new \RuntimeException('PayPal cancel billing agreement failed (HTTP ' . $http['status'] . ').');
            }
        }
    }

    /**
     * @return array{id:string,state:string}|null null if not found or error
     */
    public function getBillingAgreementStatus(string $agreementId): ?array
    {
        $token = $this->getAccessToken();

        $http = $this->send(
            'GET',
            $this->baseUrl . '/v1/payments/billing-agreements/' . rawurlencode($agreementId),
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            '',
            15,
        );

        if (!$http['ok'] || $http['status'] === 404) {
            return null;
        }

        $result = json_decode($http['body'], true);
        if (!is_array($result) || empty($result['id'])) {
            return null;
        }

        return [
            'id'    => $result['id'],
            'state' => $result['state'] ?? 'Unknown',
        ];
    }

    /**
     * Execute a billing agreement after customer approval (called with the token).
     *
     * @return array{id:string,state:string,payer_email?:string}
     */
    public function executeBillingAgreement(string $agreementToken): array
    {
        $token = $this->getAccessToken();

        $http = $this->send(
            'POST',
            $this->baseUrl . '/v1/payments/billing-agreements/' . rawurlencode($agreementToken) . '/agreement-execute',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            '{}',
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('PayPal agreement execute HTTP error: ' . $http['error']);
        }
        $result = json_decode($http['body'], true);
        if (!is_array($result) || empty($result['id'])) {
            $detail = is_array($result) ? ($result['message'] ?? '') : '';
            if ($detail === '' && !empty($result['details'][0]['issue'])) {
                $detail = $result['details'][0]['issue'];
                if (!empty($result['details'][0]['description'])) {
                    $detail .= ': ' . $result['details'][0]['description'];
                }
            }
            if ($detail === '' && !empty($result['name'])) {
                $detail = $result['name'];
            }
            throw new \RuntimeException(
                'PayPal agreement execute failed (HTTP ' . $http['status'] . '): ' . ($detail ?: 'unknown error')
            );
        }

        return [
            'id'           => $result['id'],
            'state'        => $result['state']                        ?? 'Active',
            'payer_email'  => $result['payer']['payer_info']['email'] ?? '',
        ];
    }

    /**
     * Verify a webhook against PayPal's verify-webhook-signature API.
     * Fails closed: missing webhook ID, missing headers, API errors or an
     * unsuccessful verification status all count as invalid.
     *
     * @param array<string, string> $headers transmission headers from the request
     */
    public function verifyWebhook(array $headers, string $payload): bool
    {
        if ($this->webhookId === '') {
            return false;
        }

        $required = ['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time'];
        foreach ($required as $key) {
            if (($headers[$key] ?? '') === '') {
                return false;
            }
        }

        if (!is_array(json_decode($payload, true))) {
            return false;
        }

        try {
            $token = $this->getAccessToken();
        } catch (\Throwable) {
            return false;
        }

        $http = $this->send(
            'POST',
            $this->baseUrl . '/v1/notifications/verify-webhook-signature',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            // The event must reach PayPal byte for byte: decoding and encoding
            // it again turns {} into [] and breaks the signature.
            substr((string) json_encode([
                'auth_algo'         => $headers['auth_algo'],
                'cert_url'          => $headers['cert_url'],
                'transmission_id'   => $headers['transmission_id'],
                'transmission_sig'  => $headers['transmission_sig'],
                'transmission_time' => $headers['transmission_time'],
                'webhook_id'        => $this->webhookId,
            ]), 0, -1) . ',"webhook_event":' . $payload . '}',
            15,
        );

        if (!$http['ok']) {
            return false;
        }

        $result = json_decode($http['body'], true);

        return is_array($result)
            && strtoupper((string) ($result['verification_status'] ?? '')) === 'SUCCESS';
    }

    public function handleWebhook(string $payload, string $signature): ?array
    {
        $data = json_decode($payload, true);
        if (!$data) {
            return null;
        }

        $eventType = $data['event_type'] ?? '';

        if ($eventType === 'CHECKOUT.ORDER.APPROVED') {
            $paypalOrderId = $data['resource']['id']                                ?? '';
            $orderNumber   = $data['resource']['purchase_units'][0]['reference_id'] ?? null;

            if ($paypalOrderId === '' || $orderNumber === null) {
                return null;
            }

            // The browser return may have captured already, or this capture's
            // response got lost: ask for the state before giving up. A failure
            // that stays unresolved is thrown so PayPal delivers the event again.
            $failure = null;
            try {
                $result = $this->verifyPayment($paypalOrderId);
            } catch (\Throwable $e) {
                $failure = $e;
                $result  = null;
            }
            if (($result['status'] ?? '') !== 'paid') {
                $result = $this->getOrderStatus($paypalOrderId) ?? $result;
            }
            if ($result === null) {
                throw new \RuntimeException('PayPal capture could not be confirmed.', 0, $failure);
            }

            if ($result['status'] !== 'paid') {
                return null;
            }

            return [
                'event'      => 'payment_succeeded',
                'order_id'   => $orderNumber,
                'status'     => 'paid',
                'payment_id' => $result['transaction_id'],
            ] + $result;
        }

        // Settles captures that were still pending when the customer returned.
        if ($eventType === 'PAYMENT.CAPTURE.COMPLETED') {
            $orderNumber = (string) ($data['resource']['custom_id'] ?? '');
            if ($orderNumber === '') {
                return null;
            }

            return [
                'event'      => 'payment_succeeded',
                'order_id'   => $orderNumber,
                'status'     => 'paid',
                'payment_id' => (string) ($data['resource']['id'] ?? ''),
            ] + self::amountFacts($data['resource']['amount'] ?? null);
        }

        // Every charge of a billing agreement, the setup fee included.
        if ($eventType === 'PAYMENT.SALE.COMPLETED') {
            $sale        = is_array($data['resource'] ?? null) ? $data['resource'] : [];
            $agreementId = (string) ($sale['billing_agreement_id'] ?? '');
            $amount      = $sale['amount']['total'] ?? 0;
            $currency    = strtoupper((string) ($sale['amount']['currency'] ?? ''));

            if ($agreementId === '' || !is_numeric($amount) || (float) $amount <= 0) {
                return null;
            }

            return [
                'event'           => 'invoice_paid',
                'gateway'         => 'paypal',
                'subscription_id' => $agreementId,
                'amount'          => Money::toMinorUnits((float) $amount, $currency),
                'currency'        => $currency,
                'transaction_ref' => (string) ($sale['id'] ?? $data['id'] ?? ''),
                'charged_at'      => (string) ($sale['create_time'] ?? ''),
            ];
        }

        if ($eventType === 'BILLING.SUBSCRIPTION.PAYMENT.SUCCEEDED') {
            $subId  = $data['resource']['id'] ?? '';
            $amount = $data['resource']['amount']['total']
                ?? $data['resource']['amount']['value']
                ?? 0;

            if ($subId === '' || (float) $amount <= 0) {
                return null;
            }

            $currency = strtoupper((string) ($data['resource']['amount']['currency']
                ?? $data['resource']['amount']['currency_code']
                ?? ''));

            return [
                'event'           => 'invoice_paid',
                'gateway'         => 'paypal',
                'subscription_id' => $subId,
                'amount'          => Money::toMinorUnits((float) $amount, $currency),
                'currency'        => $currency,
                // The resource id is the subscription itself; the event id is
                // what differs per charge and stays the same on redelivery.
                'transaction_ref' => (string) ($data['id'] ?? $subId),
            ];
        }

        if (str_starts_with($eventType, 'BILLING.SUBSCRIPTION.')) {
            $subId = $data['resource']['id'] ?? '';

            if ($subId === '') {
                return null;
            }

            // Map PayPal events onto the local status vocabulary. Unknown
            // events return null (ignored) instead of being treated as active.
            $stripeStatus = match ($eventType) {
                'BILLING.SUBSCRIPTION.ACTIVATED'      => 'active',
                'BILLING.SUBSCRIPTION.CANCELLED'      => 'canceled',
                'BILLING.SUBSCRIPTION.SUSPENDED'      => 'past_due',
                'BILLING.SUBSCRIPTION.EXPIRED'        => 'canceled',
                'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => 'past_due',
                default                               => null,
            };

            if ($stripeStatus === null) {
                return null;
            }

            return [
                'event'               => 'subscription_updated',
                'subscription_id'     => $subId,
                'subscription_status' => $stripeStatus,
            ];
        }

        return null;
    }

    /**
     * Execute a JSON PATCH request.
     */
    private function apiPatch(string $url, string $token, array $patches): void
    {
        $http = $this->send(
            'PATCH',
            $url,
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            (string) json_encode($patches),
            15,
        );

        if (!$http['ok']) {
            throw new \RuntimeException('PayPal PATCH error: ' . $http['error']);
        }

        if ($http['status'] >= 400) {
            $result = json_decode($http['body'], true);
            $detail = is_array($result) ? ($result['message'] ?? 'HTTP ' . $http['status']) : 'HTTP ' . $http['status'];
            throw new \RuntimeException('PayPal PATCH failed: ' . $detail);
        }
    }

    private function getAccessToken(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        $http = $this->send(
            'POST',
            $this->baseUrl . '/v1/oauth2/token',
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
                'Authorization: Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
            ],
            'grant_type=client_credentials',
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('PayPal auth HTTP error: ' . $http['error']);
        }
        $result = json_decode($http['body'], true);

        if (!is_array($result) || empty($result['access_token'])) {
            $detail = $result['error_description'] ?? $result['error'] ?? 'Unknown PayPal auth error';
            throw new \RuntimeException('PayPal auth failed: ' . $detail);
        }

        return $this->accessToken = (string) $result['access_token'];
    }
}
