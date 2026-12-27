<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAdminCommerce;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\OrderController;
use ValeApp\Application\Shop\OrderStatusEffects;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Repository\WebhookRepositoryInterface;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Repository\CountryTaxRateRepositoryInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\DownloadRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;
use ValeApp\Tests\Support\OrderControllerCollaborators;

final class OrderControllerActionsTest extends TestCase
{
    use OrderControllerCollaborators;

    /** @var array<string, mixed> */
    private array $flashes = [];

    private function controller(
        ?DownloadRepositoryInterface $downloads = null,
        ?OrderRepositoryInterface $orders = null,
        ?OrderStatusEffects $effects = null,
    ): OrderController {
        $orders ??= $this->createStub(OrderRepositoryInterface::class);
        $events        = $this->createStub(EventDispatcherInterface::class);
        $logs          = $this->createStub(OrderLogRepositoryInterface::class);
        $collaborators = $this->makeOrderCollaborators($orders, $logs, $events);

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

        return new OrderController(
            translator: $translator,
            twig: $this->createStub(Twig::class),
            orders: $orders,
            session: $session,
            products: $this->createStub(ProductRepositoryInterface::class),
            coupons: $this->createStub(CouponRepositoryInterface::class),
            orderLogs: $logs,
            settings: $this->createStub(DbalSettingsRepository::class),
            countryTaxRates: $this->createStub(CountryTaxRateRepositoryInterface::class),
            events: $events,
            webhookService: new OutboundWebhookService($this->createStub(WebhookRepositoryInterface::class)),
            orderStatusEffects: $effects ?? $collaborators['effects'],
            changeOrderStatus: $collaborators['changeOrderStatus'],
            updateOrderTracking: $collaborators['updateOrderTracking'],
            orderEstimator: $collaborators['estimator'],
            carrierCatalog: $collaborators['carriers'],
            downloadRepo: $downloads,
        );
    }

    public function testRevokeDownloadRequiresGrantBelongingToOrder(): void
    {
        $this->flashes = [];
        $downloads     = $this->createMock(DownloadRepositoryInterface::class);
        $downloads->expects($this->once())
            ->method('findGrantsByOrderId')
            ->with(1)
            ->willReturn([['id' => 6, 'order_id' => 1]]);
        $downloads->expects($this->never())->method('setRevoked');

        $controller = $this->controller($downloads);
        $request    = (new ServerRequestFactory())
            ->createServerRequest('POST', '/admin/orders/1/downloads/5/revoke')
            ->withParsedBody(['action' => 'revoke']);
        $response = $controller->revokeDownload($request, (new ResponseFactory())->createResponse(), ['id' => '1', 'dlId' => '5']);

        self::assertSame(302, $response->getStatusCode());
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testRegenerateDownloadTokenRequiresGrantBelongingToOrder(): void
    {
        $this->flashes = [];
        $downloads     = $this->createMock(DownloadRepositoryInterface::class);
        $downloads->expects($this->once())
            ->method('findGrantsByOrderId')
            ->with(1)
            ->willReturn([['id' => 8, 'order_id' => 1]]);
        $downloads->expects($this->never())->method('regenerateToken');

        $controller = $this->controller($downloads);
        $request    = (new ServerRequestFactory())->createServerRequest('POST', '/admin/orders/1/downloads/9/regenerate');
        $response   = $controller->regenerateDownloadToken($request, (new ResponseFactory())->createResponse(), ['id' => '1', 'dlId' => '9']);

        self::assertSame(302, $response->getStatusCode());
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testUpdateDownloadMetaRejectsInvalidExpiryDate(): void
    {
        $this->flashes = [];
        $downloads     = $this->createMock(DownloadRepositoryInterface::class);
        $downloads->expects($this->once())->method('findGrantsByOrderId')->with(1)->willReturn([['id' => 5, 'order_id' => 1]]);
        $downloads->expects($this->never())->method('updateDownloadMeta');

        $controller = $this->controller($downloads);
        $request    = (new ServerRequestFactory())
            ->createServerRequest('POST', '/admin/orders/1/downloads/5/update-meta')
            ->withParsedBody([
                'download_count' => '0',
                'download_limit' => '3',
                'expires_at'     => '2026-02-31',
            ]);
        $response = $controller->updateDownloadMeta($request, (new ResponseFactory())->createResponse(), ['id' => '1', 'dlId' => '5']);

        self::assertSame(302, $response->getStatusCode());
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testApproveRefundRemovesCustomerTagFromSubscriber(): void
    {
        $this->flashes = [];
        $order         = new Order('ORD-REF-1', ['email' => 'buyer@example.com', 'first_name' => 'Buyer']);
        $order->setId(3);
        $order->setStatus('refund_requested');
        $order->setCurrency('USD');
        $order->setTotal(100.0);
        $order->setPaidAt(new \DateTimeImmutable());
        $order->setPaymentMethod('cash');

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('findById')->willReturn($order);
        $orders->method('save')->willReturn($order);
        $orders->method('hasPaidOrdersByEmail')->willReturn(false);

        $subscriber = new Subscriber('buyer@example.com', 'token123');
        $subscriber->setId(55);
        $subscriber->setTags(['customer', 'pending_order']);

        $savedSubscriber = null;
        $subscribers     = $this->createStub(SubscriberRepositoryInterface::class);
        $subscribers->method('findByEmail')->willReturn($subscriber);
        $subscribers->method('save')->willReturnCallback(
            static function (Subscriber $saved) use (&$savedSubscriber): Subscriber {
                $savedSubscriber = $saved;

                return $saved;
            },
        );

        $effects = new OrderStatusEffects(
            $orders,
            $this->createStub(CouponRepositoryInterface::class),
            $subscribers,
            null,
            null,
        );

        $controller = $this->controller(null, $orders, $effects);
        $request    = (new ServerRequestFactory())
            ->createServerRequest('POST', '/admin/orders/3/refund/approve')
            ->withParsedBody(['refund_amount' => '100', 'admin_note' => 'ok']);
        $response = $controller->approveRefundRequest($request, (new ResponseFactory())->createResponse(), ['id' => '3']);

        self::assertSame(302, $response->getStatusCode());
        self::assertInstanceOf(Subscriber::class, $savedSubscriber, 'The subscriber tags must be synchronised after a refund.');
        self::assertNotContains('customer', $savedSubscriber->getTags());
        self::assertNotContains('pending_order', $savedSubscriber->getTags());
    }
}
