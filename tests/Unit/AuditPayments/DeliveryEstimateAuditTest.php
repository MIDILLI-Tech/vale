<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\DeliveryEstimateService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;

final class DeliveryEstimateAuditTest extends TestCase
{
    private function service(): DeliveryEstimateService
    {
        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $default,
        );

        return new DeliveryEstimateService($settings);
    }

    private function product(): Product
    {
        $product = new Product('Shirt', new Slug('shirt'));
        $product->setShippingTimeMin(2);
        $product->setShippingTimeMax(3);

        return $product;
    }

    public function testDigitalVariationDoesNotProduceADeliveryEstimate(): void
    {
        $estimate = $this->service()->estimateForOrder([
            [
                'product'       => $this->product(),
                'variation_row' => ['shipping_class' => 'digital'],
            ],
        ], 'DE');

        self::assertSame(['min' => null, 'max' => null], $estimate);
    }

    public function testDoNotShipVariationDoesNotProduceADeliveryEstimate(): void
    {
        $estimate = $this->service()->estimateForOrder([
            [
                'product'       => $this->product(),
                'variation_row' => ['shipping_class' => 'do_not_ship'],
            ],
        ], 'DE');

        self::assertSame(['min' => null, 'max' => null], $estimate);
    }

    public function testVariationCountryOverrideWithDigitalClassIsNotShipped(): void
    {
        $estimate = $this->service()->estimateForOrder([
            [
                'product'       => $this->product(),
                'variation_row' => [
                    'shipping_country_overrides' => json_encode([
                        'DE' => ['class' => 'digital'],
                    ]),
                ],
            ],
        ], 'DE');

        self::assertSame(['min' => null, 'max' => null], $estimate);
    }
}
