<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Infrastructure\Payment\PaymentConfirmation;
use ValeApp\Infrastructure\Payment\TwoCheckoutGateway;

final class TwoCheckoutGatewayAuditTest extends TestCase
{
    public function testVerifyPaymentReportsThePaidAmountAndCurrency(): void
    {
        $gateway = new TwoCheckoutGateway('MERCHANT', 'secret', 'word', '', '', '', static fn (): array => [
            'ok'      => true,
            'status'  => 200,
            'body'    => (string) json_encode([
                'RefNo'    => 'R-1',
                'Status'   => 'COMPLETE',
                'Total'    => '100.00',
                'Currency' => 'EUR',
            ]),
            'headers' => '',
            'error'   => '',
        ]);

        $result = $gateway->verifyPayment('R-1');

        self::assertSame('paid', $result['status']);
        self::assertSame(10000, $result['amount'] ?? null);
        self::assertSame('EUR', $result['currency'] ?? null);

        $order = new Order('ORD-1', [], null);
        $order->setCurrency('EUR');
        $order->setTotal(150.00);

        self::assertNotNull(
            PaymentConfirmation::mismatch($order, $result, true),
            'A payment that does not cover the order total must not settle it.'
        );
    }

    public function testRefundRejectsANonPositiveAmount(): void
    {
        $calls   = [];
        $gateway = new TwoCheckoutGateway('MERCHANT', 'secret', 'word', '', '', '', static function (string $method, string $url) use (&$calls): array {
            $calls[] = $method . ' ' . $url;

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => (string) json_encode(['RefundReference' => 'REF-1']),
                'headers' => '',
                'error'   => '',
            ];
        });

        try {
            $gateway->refundOrder('R-1', 0.0, 'EUR');
            self::fail('A zero refund amount must be rejected.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('greater than zero', $e->getMessage());
        }

        try {
            $gateway->refundOrder('R-1', -5.0, 'EUR');
            self::fail('A negative refund amount must be rejected.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('greater than zero', $e->getMessage());
        }

        self::assertSame([], $calls);
    }
}
