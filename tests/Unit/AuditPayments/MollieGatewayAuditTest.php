<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Payment\MollieGateway;

final class MollieGatewayAuditTest extends TestCase
{
    public function testWebhookLookupWithAnAuthFailureIsNotAcknowledged(): void
    {
        $gateway = new MollieGateway('test_key', '', '', false, static fn (): array => [
            'ok'      => true,
            'status'  => 401,
            'body'    => (string) json_encode(['status' => 401, 'title' => 'Unauthorized']),
            'headers' => '',
            'error'   => '',
        ]);

        $this->expectException(\RuntimeException::class);

        $gateway->handleWebhook('id=tr_1', '');
    }

    public function testRefundRejectsANonPositiveAmount(): void
    {
        $calls   = [];
        $gateway = new MollieGateway('test_key', '', '', false, static function (string $method, string $url, array $headers, ?string $body) use (&$calls): array {
            $calls[] = ['method' => $method, 'url' => $url, 'body' => $body];

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => (string) json_encode(['id' => 're_1', 'status' => 'pending']),
                'headers' => '',
                'error'   => '',
            ];
        });

        try {
            $gateway->refundPayment('tr_1', 0.0, 'EUR');
            self::fail('A zero refund amount must be rejected.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('greater than zero', $e->getMessage());
        }

        try {
            $gateway->refundPayment('tr_1', -5.0, 'EUR');
            self::fail('A negative refund amount must be rejected.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('greater than zero', $e->getMessage());
        }

        self::assertSame([], $calls);
    }
}
