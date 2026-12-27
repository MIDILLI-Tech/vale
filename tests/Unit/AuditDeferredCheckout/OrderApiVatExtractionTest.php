<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredCheckout;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\RequestFactory;
use Slim\Psr7\Factory\ResponseFactory;
use ValeApp\App\Controllers\Api\OrderApiController;
use ValeApp\Application\Shop\ChangeOrderStatusUseCase;
use ValeApp\Application\Shop\DeliveryEstimateService;
use ValeApp\Application\Shop\OrderShippingEstimator;
use ValeApp\Application\Shop\OrderStatusEffects;
use ValeApp\Application\Shop\OrderTrackingNotifier;
use ValeApp\Application\Shop\UpdateOrderTrackingUseCase;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shop\Entity\CountryTaxRate;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Repository\CountryTaxRateRepositoryInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\DownloadRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Shop\ShippingCarrierCatalog;

final class OrderApiVatExtractionTest extends TestCase
{
    /** @var list<Order> */
    private array $saved = [];

    /** @param array<string, string> $settingValues */
    private function settings(array $settingValues = []): DbalSettingsRepository
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static function (string $key, ?string $default = null) use ($settingValues): ?string {
                return array_key_exists($key, $settingValues) ? $settingValues[$key] : $default;
            }
        );

        return $settings;
    }

    private function controller(
        DbalSettingsRepository $settings,
        ?CountryTaxRateRepositoryInterface $countryTaxRates = null,
    ): OrderApiController {
        $this->saved = [];

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('save')->willReturnCallback(function (Order $order): Order {
            if ($order->getId() === null) {
                $order->setId(99);
            }
            $this->saved[] = $order;

            return $order;
        });
        $orders->method('generateOrderNumber')->willReturn('VL-3001');
        $orders->method('findById')->willReturn(null);

        $orderLogs = $this->createStub(OrderLogRepositoryInterface::class);
        $products  = $this->createStub(ProductRepositoryInterface::class);
        $coupons   = $this->createStub(CouponRepositoryInterface::class);
        $events    = $this->createStub(EventDispatcherInterface::class);

        $effects = new OrderStatusEffects(
            $orders,
            $coupons,
            $this->createStub(SubscriberRepositoryInterface::class),
            $this->createStub(DownloadRepositoryInterface::class),
        );

        $changeOrderStatus = new ChangeOrderStatusUseCase($orders, $orderLogs, $events, $effects);
        $estimator         = new OrderShippingEstimator($products, new DeliveryEstimateService($settings));
        $notifier          = new OrderTrackingNotifier($orderLogs, new ShippingCarrierCatalog($settings), $estimator);
        $updateTracking    = new UpdateOrderTrackingUseCase($orders, $orderLogs, $events, $notifier);

        $args = [
            'orders'              => $orders,
            'orderLogs'           => $orderLogs,
            'products'            => $products,
            'coupons'             => $coupons,
            'events'              => $events,
            'effects'             => $effects,
            'changeOrderStatus'   => $changeOrderStatus,
            'updateOrderTracking' => $updateTracking,
            'settings'            => $settings,
        ];
        if ($countryTaxRates !== null) {
            $args['countryTaxRates'] = $countryTaxRates;
        }

        return new OrderApiController(...$args);
    }

    public function testManualApiOrderExtractsIncludedGlobalVat(): void
    {
        $controller = $this->controller($this->settings([
            'currency'   => 'EUR',
            'tax_rate'   => '7',
            'tax_regime' => 'normal_vat',
        ]));

        $request = (new RequestFactory())->createRequest('POST', '/api/v1/orders')
            ->withParsedBody([
                'billing' => ['first_name' => 'Ada', 'email' => 'ada@example.com', 'country' => 'DE'],
                'items'   => [['name'  => 'Service', 'price' => 107, 'qty' => 1]],
            ]);

        $response = $controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $order = $this->saved[0];
        self::assertSame(7.0, $order->getTax(), 'Included VAT must be extracted from gross prices.');
        self::assertSame(107.0, $order->getTotal(), 'Included VAT must not be added on top of the gross total.');
        self::assertSame(7.0, $order->getItems()[0]['tax_rate']);
        self::assertSame(7.0, $order->getItems()[0]['tax_amount']);
    }

    public function testManualApiOrderUsesCountryTaxRateAndShippingVat(): void
    {
        $countryTax = CountryTaxRate::fromRow([
            'country_code' => 'DE',
            'regime'       => 'normal_vat',
            'rate'         => 19,
        ]);
        $taxRates = $this->createStub(CountryTaxRateRepositoryInterface::class);
        $taxRates->method('findByCountry')->willReturnCallback(
            static fn (string $country): ?CountryTaxRate => strtoupper($country) === 'DE' ? $countryTax : null
        );
        $taxRates->method('findFallback')->willReturn(null);

        $settings   = $this->settings([
            'currency'   => 'EUR',
            'tax_rate'   => '7',
            'tax_regime' => 'normal_vat',
        ]);
        $controller = $this->controller($settings, $taxRates);

        $request = (new RequestFactory())->createRequest('POST', '/api/v1/orders')
            ->withParsedBody([
                'billing'  => ['first_name' => 'Ada', 'email' => 'ada@example.com', 'country' => 'DE'],
                'items'    => [['name' => 'Device', 'price' => 119, 'qty' => 1]],
                'shipping' => 10,
            ]);

        $response = $controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $order = $this->saved[0];
        self::assertSame(19.0, $order->getItems()[0]['tax_rate']);
        self::assertSame(19.0, $order->getItems()[0]['tax_amount']);
        self::assertSame(20.6, $order->getTax(), 'The VAT included in shipping must be added to the order tax.');
        self::assertSame(129.0, $order->getTotal());
    }
}
