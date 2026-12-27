<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredFront;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\ShopController;
use ValeApp\Application\Seo\SeoState;
use ValeApp\Application\Shop\DeliveryEstimateService;
use ValeApp\Application\Shop\UnitPriceCalculator;
use ValeApp\Domain\Comment\Repository\CommentRepositoryInterface;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\CountryTaxRateRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductCategoryRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductPriceHistoryRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductVoteRepositoryInterface;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class ShopControllerCartAccessTest extends TestCase
{
    /** @param string[] $userTags */
    private function cartJson(array $userTags): array
    {
        $product = new Product('VIP Widget', new Slug('vip-widget'));
        $product->setId(10);
        $product->setStatus('published');
        $product->setStockStatus('in_stock');
        $product->setPrice(10.0);
        $product->setAccessTags(['pro-plan']);

        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($product);
        $products->method('findVariationsByProductIds')->willReturn([]);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(static function (string $key, mixed $default = null): mixed {
            return match ($key) {
                'cart'    => ['10' => ['qty' => 1, 'custom' => [], 'selected' => []]],
                'user_id' => 7,
                default   => $default,
            };
        });

        $subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $subscribers->method('findByUserId')->willReturnCallback(static function (int $id) use ($userTags): ?Subscriber {
            if ($id !== 7) {
                return null;
            }
            $subscriber = new Subscriber('member@example.com', 'tok');
            $subscriber->setTags($userTags);
            return $subscriber;
        });

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $default);

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(
            static fn (string $text, array $params = []): string => strtr($text, $params),
        );

        $controller = new ShopController(
            $this->createStub(Twig::class),
            $products,
            $this->createStub(ProductCategoryRepositoryInterface::class),
            $this->createStub(ProductVoteRepositoryInterface::class),
            $this->createStub(CommentRepositoryInterface::class),
            $session,
            $this->createStub(MediaRepositoryInterface::class),
            $settings,
            $this->createStub(SeoMetaRepositoryInterface::class),
            $this->createStub(CountryTaxRateRepositoryInterface::class),
            $translator,
            new SeoState(),
            $this->createStub(UserRepositoryInterface::class),
            $this->createStub(OrderRepositoryInterface::class),
            new DeliveryEstimateService($settings),
            $subscribers,
            new UnitPriceCalculator(),
            $this->createStub(ProductPriceHistoryRepositoryInterface::class),
        );

        $request  = (new ServerRequestFactory())->createServerRequest('GET', '/cart/json');
        $response = $controller->getCartJson($request, (new ResponseFactory())->createResponse());
        $decoded  = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    public function testExpiredMembershipCannotKeepRestrictedProductInCart(): void
    {
        $payload = $this->cartJson([]);

        self::assertSame([], $payload['items'] ?? null, 'Restricted product must be removed from the cart.');
        self::assertSame(0, $payload['count'] ?? null);
    }

    public function testActiveMembershipKeepsRestrictedProductInCart(): void
    {
        $payload = $this->cartJson(['pro-plan']);

        self::assertCount(1, $payload['items'] ?? []);
    }
}
