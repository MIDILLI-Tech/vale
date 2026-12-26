<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Payment;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Payment\CheckoutComGateway;
use ValeApp\Infrastructure\Payment\MollieGateway;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Payment\StripeGateway;

final class GatewayPaymentFactsTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    /** @param array<string, array<string, mixed>> $routes "METHOD path" => body */
    private function http(array $routes, int $status = 200): \Closure
    {
        return function (string $method, string $url) use ($routes, $status): array {
            $call          = $method . ' ' . parse_url($url, PHP_URL_PATH);
            $this->calls[] = $call;

            return [
                'ok'      => true,
                'status'  => $status,
                'body'    => (string) json_encode($routes[$call] ?? ['access_token' => 'token', 'expires_in' => 3600]),
                'headers' => '',
                'error'   => '',
            ];
        };
    }

    private function payPal(string $captureStatus): PayPalGateway
    {
        return new PayPalGateway('id', 'secret', true, '', '', 'WH', $this->http([
            'POST /v2/checkout/orders/PP-1/capture' => [
                'status'         => 'COMPLETED',
                'purchase_units' => [[
                    'reference_id' => 'ORD-1',
                    'payments'     => ['captures' => [[
                        'id'     => 'CAP-1',
                        'status' => $captureStatus,
                        'amount' => ['value' => '12.50', 'currency_code' => 'EUR'],
                    ]]],
                ]],
            ],
        ]));
    }

    public function testPayPalReportsWhatWasPaidForWhichOrder(): void
    {
        $payment = $this->payPal('COMPLETED')->verifyPayment('PP-1');

        self::assertSame('paid', $payment['status']);
        self::assertSame('ORD-1', $payment['order_number'] ?? null);
        self::assertSame(1250, $payment['amount'] ?? null);
        self::assertSame('EUR', $payment['currency'] ?? null);
    }

    public function testAPendingPayPalCaptureIsNotPaid(): void
    {
        self::assertSame('pending', $this->payPal('PENDING')->verifyPayment('PP-1')['status']);
    }

    public function testAPayPalAgreementChargeIsReportedAsARenewal(): void
    {
        $event = (new PayPalGateway('id', 'secret', true, '', '', 'WH'))->handleWebhook((string) json_encode([
            'id'         => 'WH-EVENT',
            'event_type' => 'PAYMENT.SALE.COMPLETED',
            'resource'   => [
                'id'                   => 'SALE-1',
                'billing_agreement_id' => 'I-1',
                'amount'               => ['total' => '1500', 'currency' => 'JPY'],
                'create_time'          => '2027-01-01T00:00:00Z',
            ],
        ]), 'sig');

        self::assertSame('invoice_paid', $event['event'] ?? null);
        self::assertSame('I-1', $event['subscription_id']);
        self::assertSame(1500, $event['amount']);
        self::assertSame('SALE-1', $event['transaction_ref']);
    }

    public function testCheckoutComAcceptsTheHexSignatureItReallySends(): void
    {
        $payload = '{"type":"payment_captured","data":{"reference":"1001","id":"pay_1"}}';
        $gateway = new CheckoutComGateway('sk_test', 'whsec');

        self::assertNotNull($gateway->handleWebhook($payload, hash_hmac('sha256', $payload, 'whsec')));
        self::assertNull($gateway->handleWebhook($payload, hash_hmac('sha256', $payload, 'other')));
    }

    public function testAFailedMollieLookupIsNotAcknowledged(): void
    {
        $gateway = new MollieGateway('test_key', '', '', false, $this->http([], 503));

        $this->expectException(\RuntimeException::class);
        $gateway->handleWebhook('id=tr_1', '');
    }

    public function testAStripeMembershipRefundTargetsTheOrdersOwnInvoice(): void
    {
        $gateway = new StripeGateway('sk_test', '', [], $this->http([
            'GET /v1/invoices/in_7'       => ['id' => 'in_7'],
            'GET /v1/invoice_payments'    => ['data' => [['payment' => ['payment_intent' => 'pi_7']]]],
            'POST /v1/refunds'            => ['id' => 're_1', 'status' => 'succeeded'],
        ]));

        self::assertSame('re_1', $gateway->refundPaymentIntent('charge:in_7', 5.0, 'EUR')['refund_id']);
        self::assertSame(['GET /v1/invoices/in_7', 'GET /v1/invoice_payments', 'POST /v1/refunds'], $this->calls);
    }

    public function testAStripeSignupRefundFindsTheFirstInvoice(): void
    {
        $body    = '';
        $gateway = new StripeGateway('sk_test', '', [], function (string $method, string $url, array $headers, ?string $sent) use (&$body): array {
            if ($method === 'POST') {
                $body = (string) $sent;
            }

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => (string) json_encode($method === 'POST' ? ['id' => 're_1'] : ['data' => [
                    ['id' => 'in_2', 'billing_reason' => 'subscription_cycle', 'payment_intent' => 'pi_2'],
                    ['id' => 'in_1', 'billing_reason' => 'subscription_create', 'payment_intent' => 'pi_1'],
                ]]),
                'headers' => '',
                'error'   => '',
            ];
        });

        $gateway->refundPaymentIntent('signup:sub_1', 5.0, 'EUR');

        self::assertStringContainsString('payment_intent=pi_1&', $body);
    }

    /** @param array<string, mixed> $routes */
    private function refundAgreement(string $reference, array $routes): array
    {
        $gateway = new PayPalGateway('id', 'secret', true, '', '', 'WH', $this->http($routes));

        return $gateway->refundAgreementPayment($reference, 'I-1', 9.99, new \DateTimeImmutable('2026-12-01 10:00:00'), 9.99, 'EUR', 'note');
    }

    public function testAPayPalRenewalRefundTargetsItsOwnSale(): void
    {
        $refund = $this->refundAgreement('charge:4CF18861HF410323U', [
            'POST /v1/payments/sale/4CF18861HF410323U/refund' => ['id' => 'RF-1', 'state' => 'completed'],
        ]);

        self::assertSame(['status' => 'completed', 'refund_id' => 'RF-1'], $refund);
        self::assertNotContains('GET /v1/payments/billing-agreements/I-1/transactions', $this->calls);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['signup:I-1'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['charge:WH-2WR32451HC0233532-67976317FL4543714'])]
    public function testAPayPalAgreementRefundFindsTheMatchingSale(string $reference): void
    {
        $charge = static fn (string $id, string $status, string $value, string $time): array => [
            'transaction_id' => $id,
            'status'         => $status,
            'amount'         => ['value' => $value, 'currency' => 'EUR'],
            'time_stamp'     => $time,
        ];
        $refund = $this->refundAgreement($reference, [
            'GET /v1/payments/billing-agreements/I-1/transactions' => ['agreement_transaction_list' => [
                $charge('I-1', 'Created', '0.00', '2026-12-01T10:00:00Z'),
                $charge('SALEOTHER', 'Completed', '4.99', '2026-12-01T10:00:00Z'),
                $charge('SALELATER', 'Completed', '9.99', '2026-12-03T10:00:00Z'),
                $charge('SALERIGHT', 'Completed', '9.99', '2026-12-01T10:00:30Z'),
            ]],
            'POST /v1/payments/sale/SALERIGHT/refund' => ['id' => 'RF-2', 'state' => 'pending'],
        ]);

        self::assertSame(['status' => 'pending', 'refund_id' => 'RF-2'], $refund);
    }

    public function testAPayPalAgreementRefundStopsWithoutAMatchingSale(): void
    {
        try {
            $this->refundAgreement('signup:I-1', [
                'GET /v1/payments/billing-agreements/I-1/transactions' => ['agreement_transaction_list' => []],
            ]);
            self::fail('The refund must not succeed.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('No matching PayPal payment', $e->getMessage());
        }
        self::assertSame([], array_filter($this->calls, static fn (string $call): bool => str_contains($call, '/refund')));
    }
}
