<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Payment\PayPalGateway;

final class PayPalGatewayAuditTest extends TestCase
{
    public function testTwoPartialRefundsOfTheSameAmountUseDifferentIdempotencyKeys(): void
    {
        $requestIds = [];
        $gateway    = new PayPalGateway('id', 'secret', true, '', '', 'WH', static function (string $method, string $url, array $headers) use (&$requestIds): array {
            if (str_contains($url, '/oauth2/token')) {
                return [
                    'ok'      => true,
                    'status'  => 200,
                    'body'    => (string) json_encode(['access_token' => 'token', 'expires_in' => 3600]),
                    'headers' => '',
                    'error'   => '',
                ];
            }

            foreach ($headers as $header) {
                if (stripos($header, 'PayPal-Request-Id:') === 0) {
                    $requestIds[] = trim(substr($header, strlen('PayPal-Request-Id:')));
                }
            }

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => (string) json_encode(['id' => 'RF-' . count($requestIds), 'state' => 'completed']),
                'headers' => '',
                'error'   => '',
            ];
        });

        $reference = 'charge:SALE1234567890123';
        $paidAt    = new \DateTimeImmutable('2026-12-01 10:00:00');

        $gateway->refundAgreementPayment($reference, 'I-1', 9.99, $paidAt, 4.0, 'EUR', 'first partial refund');
        $gateway->refundAgreementPayment($reference, 'I-1', 9.99, $paidAt, 4.0, 'EUR', 'second partial refund', 4.0);
        $gateway->refundAgreementPayment($reference, 'I-1', 9.99, $paidAt, 4.0, 'EUR', 'repeated after a timeout', 4.0);

        self::assertCount(3, $requestIds);
        self::assertNotSame($requestIds[0], $requestIds[1]);
        self::assertSame($requestIds[1], $requestIds[2], 'A repeated refund must not be paid twice.');
    }
}
