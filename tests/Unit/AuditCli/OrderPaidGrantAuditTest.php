<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use DI\Container;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Consent\CaptchaUsageInterface;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\DownloadRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Cache\PageCache;
use ValeApp\Infrastructure\Cache\PageCacheInvalidator;
use ValeApp\Infrastructure\Event\EventDispatcher;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

#[CoversNothing]
final class OrderPaidGrantAuditTest extends TestCase
{
    public function testOrderPaidCreatesDownloadGrantForDigitalVariationOfPhysicalProduct(): void
    {
        $product = Product::fromRow([
            'id'             => 10, 'name' => 'Physical parent', 'slug' => 'physical-parent',
            'shipping_class' => 'physical', 'download_source' => 'none',
        ]);
        $order = Order::fromRow(
            ['id' => 55, 'order_number' => 'VL-55', 'status' => 'processing', 'currency' => 'EUR', 'total' => 10.0],
            [['product_id' => 10, 'variation_id' => 5, 'qty' => 1, 'name' => 'Digital option']],
        );

        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($product);
        $products->method('findVariationsByProductId')->willReturn([[
            'id'             => 5, 'product_id' => 10, 'sku' => 'SKU-5', 'price' => 10.0,
            'download_mode'  => 'internal', 'download_file_id' => 77,
            'download_limit' => 3, 'download_expiry_days' => 7,
            'download_url'   => null, 'download_url_proxy' => 0,
            'attributes'     => '{}',
        ]]);
        $products->method('findVariationDownloadFileIds')->willReturn([77]);

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('claimInventoryProcessing')->willReturn(true);

        $grants    = [];
        $downloads = $this->createStub(DownloadRepositoryInterface::class);
        $downloads->method('createGrant')->willReturnCallback(static function (array $data) use (&$grants): int {
            $grants[] = $data;
            return count($grants);
        });

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, ?string $default = null): ?string => $default);
        $settingsRepo = $this->createStub(SettingsRepositoryInterface::class);
        $settingsRepo->method('get')->willReturnCallback(static fn (string $key, ?string $default = null): ?string => $default);

        $dummyWebhook = new class () {
            public function dispatch(string $event, array $payload): void
            {
            }
        };
        $dummyMail = new class () {
            public function sendTemplate(mixed ...$args): bool
            {
                return true;
            }
        };
        $dummyInvalidator = new class () {
        };
        $dummyCaptcha = new class () implements CaptchaUsageInterface {
            public function usesProviderCaptcha(): bool
            {
                return false;
            }
            public function noteContent(?string $body): void
            {
            }
            public function invalidate(): void
            {
            }
        };

        $cacheDir = sys_get_temp_dir() . '/vl_events_audit_' . bin2hex(random_bytes(6));
        mkdir($cacheDir, 0775, true);

        try {
            $container = new Container();
            $container->set(EventDispatcherInterface::class, new EventDispatcher());
            $container->set(OutboundWebhookService::class, $dummyWebhook);
            $container->set(ProductRepositoryInterface::class, $products);
            $container->set(OrderRepositoryInterface::class, $orders);
            $container->set(DownloadRepositoryInterface::class, $downloads);
            $container->set(PageCache::class, new PageCache($cacheDir, 60, [], false));
            $container->set(PageCacheInvalidator::class, $dummyInvalidator);
            $container->set(CaptchaUsageInterface::class, $dummyCaptcha);
            $container->set(SettingsRepositoryInterface::class, $settingsRepo);
            $container->set(DbalSettingsRepository::class, $settings);
            $container->set(MailService::class, $dummyMail);

            $register = require base_path('bootstrap/events.php');
            $register($container);

            $container->get(EventDispatcherInterface::class)->doAction('order.paid', $order);

            self::assertNotEmpty($grants, 'digital variation downloads must be granted even when the parent is physical');
            self::assertSame(5, $grants[0]['variation_id']);
            self::assertSame('internal', $grants[0]['source_type']);
            self::assertSame(77, $grants[0]['source_file_id']);
            self::assertSame(3, $grants[0]['download_limit']);
        } finally {
            @rmdir($cacheDir);
        }
    }
}
