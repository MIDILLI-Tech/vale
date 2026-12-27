<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAdminCommerce;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\CouponController;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Shop\Entity\Coupon;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductCategoryRepositoryInterface;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class CouponControllerValidationTest extends TestCase
{
    private ?Coupon $savedCoupon = null;
    /** @var array<string, mixed> */
    private array $flashes = [];

    private function controller(): CouponController
    {
        $this->savedCoupon = null;
        $this->flashes     = [];

        $coupons = $this->createStub(CouponRepositoryInterface::class);
        $coupons->method('findByCode')->willReturn(null);
        $coupons->method('save')->willReturnCallback(function (Coupon $coupon): Coupon {
            $this->savedCoupon = $coupon;

            return $coupon;
        });

        $session = $this->createStub(SessionManager::class);
        $session->method('flash')->willReturnCallback(function (string $key, mixed $value = null): void {
            $this->flashes[$key] = $value;
        });

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(
            static fn (string $key, array $replacements = []): string => strtr($key, $replacements),
        );

        return new CouponController(
            translator: $translator,
            twig: $this->createStub(Twig::class),
            coupons: $coupons,
            session: $session,
            categories: $this->createStub(ProductCategoryRepositoryInterface::class),
            plans: $this->createStub(PlanRepositoryInterface::class),
        );
    }

    /** @return array<string, mixed> */
    private function body(array $extra = []): array
    {
        return array_merge([
            'code'   => 'SAVE10',
            'type'   => 'percent',
            'amount' => '10',
        ], $extra);
    }

    public function testStoreRejectsStartDateAfterExpiry(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/coupons')
            ->withParsedBody($this->body([
                'starts_at'  => '2030-01-01T00:00',
                'expires_at' => '2029-01-01T00:00',
            ]));
        $this->controller()->store($request, (new ResponseFactory())->createResponse());

        self::assertNull($this->savedCoupon, 'A coupon whose window ends before it starts must be refused.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testStoreRejectsNegativeMaxUses(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/coupons')
            ->withParsedBody($this->body(['max_uses' => '-1']));
        $this->controller()->store($request, (new ResponseFactory())->createResponse());

        self::assertNull($this->savedCoupon, 'A negative total usage limit must be rejected.');
        self::assertArrayHasKey('error', $this->flashes);
    }

    public function testStoreRejectsUnknownTargetType(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/coupons')
            ->withParsedBody($this->body(['target_type' => 'subscription']));
        $this->controller()->store($request, (new ResponseFactory())->createResponse());

        self::assertNull($this->savedCoupon, 'An unknown coupon target type must be rejected.');
        self::assertArrayHasKey('error', $this->flashes);
    }
}
