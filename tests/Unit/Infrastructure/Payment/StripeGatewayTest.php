<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Payment;

use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Infrastructure\Payment\StripeGateway;

final class StripeGatewayTest extends TestCase
{
    public function testGetNameReturnsStripe(): void
    {
        $gateway = new StripeGateway('sk_test_dummy');
        $this->assertSame('stripe', $gateway->getName());
    }

    public function testCreatePaymentThrowsExceptionOnInvalidKey(): void
    {
        $gateway = new StripeGateway('sk_test_invalid_key');
        $order   = new Order('ORD-1001', [
            'first_name' => 'Hans',
            'last_name'  => 'Müller',
            'email'      => 'hans@example.de',
            'address'    => 'Berliner Str. 12',
            'city'       => 'Berlin',
            'state'      => 'Berlin',
            'postcode'   => '10115',
            'country'    => 'DE',
        ]);
        $order->setTotal(50.00);
        $order->setCurrency('EUR');

        $this->expectException(\RuntimeException::class);
        $gateway->createPayment($order);
    }

    public function testInvoicePaidMapsToTheInvoicePaidEvent(): void
    {
        $gateway = new StripeGateway('sk_test_dummy', 'whsec_unit_test');
        $payload = (string) json_encode([
            'type' => 'invoice.paid',
            'data' => ['object' => [
                'id'           => 'in_unit_1',
                'subscription' => 'sub_unit_1',
                'customer'     => 'cus_unit_1',
                'amount_paid'  => 1999,
                'currency'     => 'eur',
            ]],
        ]);
        $timestamp = time();
        $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_unit_test');

        $event = $gateway->handleWebhook($payload, $signature);

        self::assertIsArray($event);
        self::assertSame('invoice_paid', $event['event']);
        self::assertSame('sub_unit_1', $event['subscription_id']);
        self::assertSame(1999, $event['amount']);
        self::assertSame('EUR', $event['currency']);
        self::assertSame('in_unit_1', $event['invoice_id']);
    }

    public function testVoidInvoicePostsToTheVoidEndpoint(): void
    {
        $requests = [];
        $gateway  = new StripeGateway('sk_test_dummy', '', [], function (string $method, string $url) use (&$requests): array {
            $requests[] = $method . ' ' . parse_url($url, PHP_URL_PATH);

            return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['id' => 'in_void', 'status' => 'void']), 'headers' => '', 'error' => ''];
        });

        self::assertTrue($gateway->voidInvoice('in_void'));
        self::assertSame(['POST /v1/invoices/in_void/void'], $requests);
    }

    public function testInvoicePaymentFailedMapsToTheInvoiceFailedEvent(): void
    {
        $gateway = new StripeGateway('sk_test_dummy', 'whsec_unit_test');
        $payload = (string) json_encode([
            'type' => 'invoice.payment_failed',
            'data' => ['object' => [
                'id'             => 'in_unit_failed',
                'subscription'   => 'sub_unit_1',
                'customer'       => 'cus_unit_1',
                'amount_due'     => 499,
                'currency'       => 'eur',
                'billing_reason' => 'subscription_update',
            ]],
        ]);
        $timestamp = time();
        $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_unit_test');

        $event = $gateway->handleWebhook($payload, $signature);

        self::assertIsArray($event);
        self::assertSame('invoice_failed', $event['event']);
        self::assertSame('sub_unit_1', $event['subscription_id']);
        self::assertSame(499, $event['amount_due']);
        self::assertSame('EUR', $event['currency']);
        self::assertSame('subscription_update', $event['billing_reason']);
    }

    public function testChangingThePlanUpdatesTheSubscriptionItemWithProration(): void
    {
        $requests = [];
        $gateway  = new StripeGateway('sk_test_dummy', '', [], function (string $method, string $url, array $headers = [], ?string $body = null) use (&$requests): array {
            $requests[] = ['method' => $method, 'path' => parse_url($url, PHP_URL_PATH), 'body' => $body];

            $payload = $method === 'GET'
                ? [
                    'id'    => 'sub_unit_plan',
                    'items' => ['data' => [[
                        'id'    => 'si_unit_1',
                        'price' => ['product' => 'prod_unit_1', 'recurring' => ['interval' => 'month']],
                    ]]],
                ]
                : ['id' => 'sub_unit_plan', 'status' => 'active'];

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => (string) json_encode($payload),
                'headers' => '',
                'error'   => '',
            ];
        });

        $result = $gateway->changeSubscriptionPlan('sub_unit_plan', 1999, 'EUR', 'monthly', 'Pro Plan');

        self::assertSame('sub_unit_plan', $result['id']);
        self::assertSame('GET', $requests[0]['method']);
        self::assertSame('/v1/subscriptions/sub_unit_plan', $requests[0]['path']);
        self::assertSame('POST', $requests[1]['method']);

        parse_str((string) $requests[1]['body'], $sent);

        self::assertSame('si_unit_1', $sent['items'][0]['id']);
        self::assertSame('1999', $sent['items'][0]['price_data']['unit_amount']);
        self::assertSame('eur', $sent['items'][0]['price_data']['currency']);
        self::assertSame('prod_unit_1', $sent['items'][0]['price_data']['product']);
        self::assertSame('month', $sent['items'][0]['price_data']['recurring']['interval']);
        self::assertSame('create_prorations', $sent['proration_behavior']);
    }

    public function testAnArchivedProductFallsBackToAFreshPrice(): void
    {
        $requests = [];
        $gateway  = new StripeGateway('sk_test_dummy', '', [], function (string $method, string $url, array $headers = [], ?string $body = null) use (&$requests): array {
            $path       = (string) parse_url($url, PHP_URL_PATH);
            $requests[] = $path;
            $payload    = [];

            if ($path === '/v1/subscriptions/sub_archived' && $method === 'GET') {
                $payload = [
                    'id'    => 'sub_archived',
                    'items' => ['data' => [['id' => 'si_archived', 'price' => ['product' => 'prod_archived']]]],
                ];
            } elseif ($path === '/v1/subscriptions/sub_archived') {
                if (count(array_filter($requests, static fn (string $p): bool => $p === '/v1/products')) === 0) {
                    $payload = ['error' => ['message' => 'The product prod_archived is marked as inactive, and thus no new subscriptions can be create to any plans of this product.']];
                } else {
                    $payload = ['id' => 'sub_archived', 'status' => 'active'];
                }
            } elseif ($path === '/v1/products') {
                $payload = ['id' => 'prod_fresh'];
            } elseif ($path === '/v1/prices') {
                $payload = ['id' => 'price_fresh'];
            }

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => (string) json_encode($payload),
                'headers' => '',
                'error'   => '',
            ];
        });

        $result = $gateway->changeSubscriptionPlan('sub_archived', 1999, 'EUR', 'monthly', 'Pro Plan');

        self::assertSame('sub_archived', $result['id']);
        self::assertSame(
            ['/v1/subscriptions/sub_archived', '/v1/subscriptions/sub_archived', '/v1/products', '/v1/prices', '/v1/subscriptions/sub_archived'],
            $requests,
        );
    }

    public function testChangingToAFreePlanIsRejected(): void
    {
        $gateway = new StripeGateway('sk_test_dummy', '', [], static fn (): array => [
            'ok'      => true,
            'status'  => 200,
            'body'    => (string) json_encode([
                'id'    => 'sub_free_plan',
                'items' => ['data' => [['id' => 'si_free', 'price' => ['product' => 'prod_free']]]],
            ]),
            'headers' => '',
            'error'   => '',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Free plans cannot be selected');

        $gateway->changeSubscriptionPlan('sub_free_plan', 0, 'EUR', 'monthly', 'Free Plan');
    }

    public function testCreatePaymentWithShippingAddress(): void
    {
        $gateway = new StripeGateway('sk_test_invalid_key');
        $order   = new Order('ORD-1002', [
            'first_name' => 'John',
            'last_name'  => 'Doe',
            'email'      => 'john@example.com',
            'address'    => '123 Main St',
            'city'       => 'Munich',
            'state'      => 'Bavaria',
            'postcode'   => '80331',
            'country'    => 'DE',
        ]);
        $order->setShippingAddress([
            'first_name' => 'Max',
            'last_name'  => 'Mustermann',
            'address'    => 'Hauptstr. 1',
            'city'       => 'Berlin',
            'state'      => 'Berlin',
            'postcode'   => '10115',
            'country'    => 'DE',
        ]);
        $order->setTotal(100.00);
        $order->setCurrency('EUR');

        $this->expectException(\RuntimeException::class);
        $gateway->createPayment($order);
    }
}
