<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAdminCommerce;

use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\OrderController;
use ValeApp\Application\Shop\OrderStatusEffects;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Repository\WebhookRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Coupon;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\CountryTaxRateRepositoryInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Cache\AdminSearchCache;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;
use ValeApp\Tests\Support\OrderControllerCollaborators;

final class OrderControllerCouponTest extends TestCase
{
    use OrderControllerCollaborators;

    private ?Order $savedOrder = null;
    private int $increments    = 0;
    private int $decrements    = 0;
    /** @var array<string, mixed> */
    private array $flashes = [];

    /** @param array<int, Product> $products */
    private function store(
        array $body,
        ?Coupon $coupon = null,
        array $products = [],
        int $usesByEmail = 0,
        bool $claimCouponReturn = false,
    ): OrderController {
        $this->savedOrder  = null;
        $this->increments  = 0;
        $this->decrements  = 0;
        $this->flashes     = [];

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('generateOrderNumber')->willReturn('ORD-TEST-1');
        $orders->method('save')->willReturnCallback(function (Order $order): Order {
            if ($order->getId() === null) {
                $order->setId(123);
            }
            $this->savedOrder = $order;

            return $order;
        });
        $orders->method('claimCouponReturn')->willReturn($claimCouponReturn);

        $coupons = $this->createStub(CouponRepositoryInterface::class);
        $coupons->method('findByCode')->willReturn($coupon);
        $coupons->method('countUsesByEmail')->willReturn($usesByEmail);
        $coupons->method('incrementUses')->willReturnCallback(function (): void {
            $this->increments++;
        });
        $coupons->method('decrementUses')->willReturnCallback(function (): void {
            $this->decrements++;
        });

        $productsRepo = $this->createStub(ProductRepositoryInterface::class);
        $productsRepo->method('findById')->willReturnCallback(
            static fn (int $id): ?Product => $products[$id] ?? null,
        );
        $productsRepo->method('findVariationsByProductId')->willReturn([]);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'user_id'   => 1,
                'user_name' => 'Admin',
                default     => $default,
            },
        );
        $session->method('flash')->willReturnCallback(function (string $key, mixed $value = null): void {
            $this->flashes[$key] = $value;
        });

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(
            static fn (string $key, array $replacements = []): string => strtr($key, $replacements),
        );

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'tax_rate'         => '19',
                'tax_default_rate' => '19',
                'tax_regime'       => 'normal_vat',
                default            => $default,
            },
        );

        $taxRates = $this->createStub(CountryTaxRateRepositoryInterface::class);
        $taxRates->method('findByCountry')->willReturn(null);
        $taxRates->method('findFallback')->willReturn(null);

        $events    = $this->createStub(EventDispatcherInterface::class);
        $orderLogs = $this->createStub(OrderLogRepositoryInterface::class);

        $collaborators = $this->makeOrderCollaborators($orders, $orderLogs, $events);
        $effects       = new OrderStatusEffects($orders, $coupons, null, null, null);

        $controller = new OrderController(
            translator: $translator,
            twig: $this->createStub(Twig::class),
            orders: $orders,
            session: $session,
            products: $productsRepo,
            coupons: $coupons,
            orderLogs: $orderLogs,
            settings: $settings,
            countryTaxRates: $taxRates,
            events: $events,
            webhookService: new OutboundWebhookService($this->createStub(WebhookRepositoryInterface::class)),
            orderStatusEffects: $effects,
            changeOrderStatus: $collaborators['changeOrderStatus'],
            updateOrderTracking: $collaborators['updateOrderTracking'],
            orderEstimator: $collaborators['estimator'],
            carrierCatalog: $collaborators['carriers'],
            searchCache: new AdminSearchCache($this->createStub(CacheInterface::class)),
        );

        $request  = (new ServerRequestFactory())->createServerRequest('POST', '/admin/orders')->withParsedBody($body);
        $response = $controller->store($request, (new ResponseFactory())->createResponse());
        self::assertSame(302, $response->getStatusCode());

        return $controller;
    }

    /** @return array<string, mixed> */
    private function baseBody(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Ada',
            'email'      => 'buyer@example.com',
            'items'      => [['name' => 'Widget', 'qty' => 1, 'price' => '100']],
        ], $extra);
    }

    private function coupon(string $code, string $type, float $amount): Coupon
    {
        $coupon = new Coupon($code, $type, $amount);
        $coupon->setId(77);
        $coupon->setEnabled(true);

        return $coupon;
    }

    private function product(int $id, array $categoryIds = [], float $price = 0.0): Product
    {
        $product = new Product('Product ' . $id, new Slug('product-' . $id));
        $product->setId($id);
        $product->setPrice($price);
        $product->setCategoryIds($categoryIds);

        return $product;
    }

    public function testFreeShippingCouponZeroesShippingOnManualOrder(): void
    {
        $coupon = $this->coupon('FREESHIP', 'fixed_cart', 0.0);
        $coupon->setFreeShipping(true);

        $this->store($this->baseBody([
            'shipping'    => '10',
            'coupon_code' => 'FREESHIP',
        ]), $coupon);

        self::assertInstanceOf(Order::class, $this->savedOrder);
        self::assertSame(0.0, $this->savedOrder->getShipping(), 'A free-shipping coupon must zero the shipping cost.');
        self::assertSame(100.0, $this->savedOrder->getTotal());
    }

    public function testMembershipTargetCouponIsRejectedOnManualProductOrder(): void
    {
        $coupon = $this->coupon('MEMBERONLY', 'percent', 10.0);
        $coupon->setTargetType('membership');

        $this->store($this->baseBody(['coupon_code' => 'MEMBERONLY']), $coupon);

        self::assertInstanceOf(Order::class, $this->savedOrder);
        self::assertSame(0.0, $this->savedOrder->getDiscount(), 'A membership coupon must not discount a shop order.');
        self::assertSame(100.0, $this->savedOrder->getTotal());
        self::assertNull($this->savedOrder->getCouponCode());
        self::assertSame(0, $this->increments);
    }

    public function testRestrictedProductCouponIsRejectedWhenCartHasNoEligibleLine(): void
    {
        $coupon = $this->coupon('ONLYONE', 'percent', 10.0);
        $coupon->setAllowedProductIds([1]);

        $products = [2 => $this->product(2, [20], 100.0)];
        $this->store($this->baseBody([
            'coupon_code' => 'ONLYONE',
            'items'       => [['product_id' => 2, 'name' => '', 'qty' => 1, 'price' => '100']],
        ]), $coupon, $products);

        self::assertInstanceOf(Order::class, $this->savedOrder);
        self::assertSame(0.0, $this->savedOrder->getDiscount());
        self::assertSame(100.0, $this->savedOrder->getTotal());
        self::assertNull($this->savedOrder->getCouponCode());
    }

    public function testCouponMaxUsesPerEmailIsEnforcedOnManualOrder(): void
    {
        $coupon = $this->coupon('ONEPERMAIL', 'percent', 10.0);
        $coupon->setMaxUsesPerEmail(1);

        $this->store($this->baseBody(['coupon_code' => 'ONEPERMAIL']), $coupon, [], 1);

        self::assertInstanceOf(Order::class, $this->savedOrder);
        self::assertSame(0.0, $this->savedOrder->getDiscount(), 'The e-mail usage limit must block the coupon.');
        self::assertSame(100.0, $this->savedOrder->getTotal());
        self::assertNull($this->savedOrder->getCouponCode());
    }

    public function testCheapestApplyScopeDiscountsOnlyTheCheapestUnit(): void
    {
        $coupon = $this->coupon('CHEAP10', 'percent', 10.0);
        $coupon->setApplyScope(Coupon::APPLY_SCOPE_CHEAPEST);

        $products = [
            1 => $this->product(1, [], 10.0),
            2 => $this->product(2, [], 20.0),
        ];
        $this->store($this->baseBody([
            'coupon_code' => 'CHEAP10',
            'items'       => [
                ['product_id' => 1, 'name' => '', 'qty' => 1, 'price' => '10'],
                ['product_id' => 2, 'name' => '', 'qty' => 1, 'price' => '20'],
            ],
        ]), $coupon, $products);

        self::assertInstanceOf(Order::class, $this->savedOrder);
        self::assertEqualsWithDelta(1.0, $this->savedOrder->getDiscount(), 0.001);
        self::assertEqualsWithDelta(29.0, $this->savedOrder->getTotal(), 0.001);
    }

    public function testInitiallyCancelledManualOrderReturnsTheReservedCouponUse(): void
    {
        $coupon = $this->coupon('CANCEL10', 'percent', 10.0);

        $this->store($this->baseBody([
            'coupon_code' => 'CANCEL10',
            'status'      => 'cancelled',
        ]), $coupon, [], 0, true);

        self::assertSame(1, $this->increments);
        self::assertSame(1, $this->decrements, 'A cancelled order never paid, so its reserved coupon use must go back.');
        self::assertInstanceOf(Order::class, $this->savedOrder);
        self::assertTrue($this->savedOrder->isCouponReturned());
    }

    public function testManualOrderRejectsUnknownPaymentMethod(): void
    {
        $this->store($this->baseBody(['payment_method' => 'bitcoin']));

        self::assertNull($this->savedOrder, 'An unknown payment method must be rejected.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testCouponPreviewRejectsMembershipCoupon(): void
    {
        $coupon = $this->coupon('MEMBERONLY', 'percent', 10.0);
        $coupon->setTargetType('membership');

        $coupons = $this->createStub(CouponRepositoryInterface::class);
        $coupons->method('findByCode')->willReturn($coupon);

        $orders        = $this->createStub(OrderRepositoryInterface::class);
        $events        = $this->createStub(EventDispatcherInterface::class);
        $collaborators = $this->makeOrderCollaborators(
            $orders,
            $this->createStub(OrderLogRepositoryInterface::class),
            $events,
        );

        $controller = new OrderController(
            translator: $this->createStub(Translator::class),
            twig: $this->createStub(Twig::class),
            orders: $orders,
            session: $this->createStub(SessionManager::class),
            products: $this->createStub(ProductRepositoryInterface::class),
            coupons: $coupons,
            orderLogs: $this->createStub(OrderLogRepositoryInterface::class),
            settings: $this->createStub(DbalSettingsRepository::class),
            countryTaxRates: $this->createStub(CountryTaxRateRepositoryInterface::class),
            events: $events,
            webhookService: new OutboundWebhookService($this->createStub(WebhookRepositoryInterface::class)),
            orderStatusEffects: $collaborators['effects'],
            changeOrderStatus: $collaborators['changeOrderStatus'],
            updateOrderTracking: $collaborators['updateOrderTracking'],
            orderEstimator: $collaborators['estimator'],
            carrierCatalog: $collaborators['carriers'],
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/admin/orders/coupon-preview')
            ->withParsedBody(['code' => 'MEMBERONLY', 'subtotal' => '100']);
        $response = $controller->couponPreview($request, (new ResponseFactory())->createResponse());

        $payload = json_decode((string) $response->getBody(), true);
        self::assertIsArray($payload);
        self::assertFalse($payload['valid']);
        self::assertEqualsWithDelta(0.0, (float) $payload['discount'], 0.001);
    }
}
