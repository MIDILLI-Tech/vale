<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredCheckout;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\CheckoutController;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Form\Repository\FormRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Repository\WebhookRepositoryInterface;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\CountryTaxRateRepositoryInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Payment\StripeGateway;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class CheckoutAutoRefundTest extends TestCase
{
    /** @param array<string, string> $values */
    private function settings(array $values = []): DbalSettingsRepository
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static function (string $key, ?string $default = null) use ($values): ?string {
                return array_key_exists($key, $values) ? $values[$key] : $default;
            }
        );

        return $settings;
    }

    private function translator(): Translator
    {
        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(
            static function (string $key, array $replacements = []): string {
                return strtr($key, array_map(static fn ($v): string => (string) $v, $replacements));
            }
        );

        return $translator;
    }

    private function digitalProduct(): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(1);
        $product->method('getName')->willReturn('Ebook');
        $product->method('isDigital')->willReturn(true);
        $product->method('getRefundMode')->willReturn('use_global');

        return $product;
    }

    private function order(string $paymentMethod = 'stripe', string $transactionId = 'pi_test_123'): Order
    {
        $order = new Order('ORD-REF-1', ['email' => 'buyer@example.com']);
        $order->setId(10);
        $order->setStatus('processing');
        $order->setPaidAt(new \DateTimeImmutable());
        $order->setCreatedAt(new \DateTimeImmutable());
        $order->setSubtotal(10.0);
        $order->setTotal(10.0);
        $order->setCurrency('EUR');
        $order->setPaymentMethod($paymentMethod);
        $order->setTransactionId($transactionId);
        $order->setItems([[
            'product_id' => 1,
            'name'       => 'Ebook',
            'qty'        => 1,
            'price'      => 10.0,
            'subtotal'   => 10.0,
        ]]);

        return $order;
    }

    /**
     * @param list<array<int, mixed>> $logs
     * @param array<string, mixed>    $flashes
     * @param list<string>            $events
     * @param list<string>            $requests
     */
    private function controller(
        Order $order,
        StripeGateway $stripe,
        array &$logs,
        array &$flashes,
        array &$events,
        array $settings = [],
    ): CheckoutController {
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($this->digitalProduct());
        $products->method('findByIds')->willReturn([1 => $this->digitalProduct()]);
        $products->method('findVariationsByProductIds')->willReturn([]);

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('findByOrderNumber')->willReturn($order);
        $orders->method('save')->willReturn($order);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);
        $session->method('set')->willReturnCallback(
            static function (string $key, mixed $value) use (&$flashes): void {
                $flashes[$key] = $value;
            }
        );

        $eventsStub = $this->createStub(EventDispatcherInterface::class);
        $eventsStub->method('doAction')->willReturnCallback(
            static function (string $event) use (&$events): void {
                $events[] = $event;
            }
        );

        $orderLogs = $this->createStub(OrderLogRepositoryInterface::class);
        $orderLogs->method('add')->willReturnCallback(
            static function (int $orderId, string $event, ?string $note, string $type, ?int $userId, ?string $addedBy) use (&$logs): void {
                $logs[] = [$orderId, $event, $note, $type, $userId, $addedBy];
            }
        );

        return new CheckoutController(
            twig: $this->createStub(Twig::class),
            products: $products,
            orders: $orders,
            session: $session,
            settings: $this->settings($settings + [
                'refunds_enabled'              => '1',
                'auto_accept_digital_refunds'  => '1',
            ]),
            forms: $this->createStub(FormRepositoryInterface::class),
            coupons: $this->createStub(CouponRepositoryInterface::class),
            countryTaxRates: $this->createStub(CountryTaxRateRepositoryInterface::class),
            events: $eventsStub,
            webhookService: new OutboundWebhookService($this->createStub(WebhookRepositoryInterface::class)),
            gateways: [$stripe],
            orderLogs: $orderLogs,
            translator: $this->translator(),
        );
    }

    /** @return array{ok: bool, status: int, body: string, headers: string, error: string} */
    private function stripeResponse(int $status, array $body): array
    {
        return [
            'ok'      => $status >= 200 && $status < 300,
            'status'  => $status,
            'body'    => (string) json_encode($body),
            'headers' => '',
            'error'   => '',
        ];
    }

    public function testAutoAcceptedDigitalRefundCallsGatewayAndLogsRefundId(): void
    {
        $requests = [];
        $stripe   = new StripeGateway('sk_test', '', [], static function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$requests): array {
            $requests[] = $method . ' ' . parse_url($url, PHP_URL_PATH);

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => json_encode(['id' => 're_123', 'status' => 'succeeded']),
                'headers' => '',
                'error'   => '',
            ];
        });

        $order      = $this->order();
        $logs       = [];
        $flashes    = [];
        $events     = [];
        $controller = $this->controller($order, $stripe, $logs, $flashes, $events);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/checkout/request-refund')
            ->withParsedBody([
                'order_number' => 'ORD-REF-1',
                'email'        => 'buyer@example.com',
                'reason'       => 'Changed my mind',
            ]);

        $response = $controller->requestRefund($request, new Response());

        self::assertSame(302, $response->getStatusCode());
        self::assertContains('POST /v1/refunds', $requests, 'An auto-accepted paid refund must call the gateway refund API.');
        self::assertSame('refunded', $order->getStatus());

        $refundLogs = array_values(array_filter($logs, static fn (array $log): bool => $log[1] === 'payment_refunded'));
        self::assertCount(1, $refundLogs);
        self::assertStringContainsString('re_123', (string) $refundLogs[0][2]);
    }

    public function testFailedGatewayRefundFallsBackToManualReview(): void
    {
        $requests = [];
        $stripe   = new StripeGateway('sk_test', '', [], static function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$requests): array {
            $requests[] = $method . ' ' . parse_url($url, PHP_URL_PATH);

            return [
                'ok'      => false,
                'status'  => 500,
                'body'    => json_encode(['error' => ['message' => 'Gateway down']]),
                'headers' => '',
                'error'   => '',
            ];
        });

        $order      = $this->order();
        $logs       = [];
        $flashes    = [];
        $events     = [];
        $controller = $this->controller($order, $stripe, $logs, $flashes, $events);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/checkout/request-refund')
            ->withParsedBody([
                'order_number' => 'ORD-REF-1',
                'email'        => 'buyer@example.com',
            ]);

        $response = $controller->requestRefund($request, new Response());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(['POST /v1/refunds'], $requests);
        self::assertSame('refund_requested', $order->getStatus(), 'A failed gateway refund must not be marked refunded.');
        self::assertArrayHasKey('flash_error', $flashes);
        self::assertStringContainsString('could not be completed', (string) $flashes['flash_error']);
    }

    public function testUnsupportedOfflinePaymentFallsBackToManualReview(): void
    {
        $requests = [];
        $stripe   = new StripeGateway('sk_test', '', [], static function () use (&$requests): array {
            $requests[] = 'unexpected';

            return [
                'ok'      => true,
                'status'  => 200,
                'body'    => json_encode(['id' => 're_unexpected']),
                'headers' => '',
                'error'   => '',
            ];
        });

        $order      = $this->order('banktransfer', 'bank-ref-1');
        $logs       = [];
        $flashes    = [];
        $events     = [];
        $controller = $this->controller($order, $stripe, $logs, $flashes, $events, ['auto_accept_digital_refunds' => '1']);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/checkout/request-refund')
            ->withParsedBody([
                'order_number' => 'ORD-REF-1',
                'email'        => 'buyer@example.com',
            ]);

        $response = $controller->requestRefund($request, new Response());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame([], $requests);
        self::assertSame('refund_requested', $order->getStatus(), 'A paid order without gateway refund support needs manual review.');
    }
}
