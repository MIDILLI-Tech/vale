<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Shop\ShippingCarrierCatalog;

final class ShippingCarrierCatalogAuditTest extends TestCase
{
    public function testCarrierLookupIsCaseInsensitiveAndOtherUsesTheNumberAsUrl(): void
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(static function (string $key, ?string $default = null): ?string {
            if ($key !== 'custom_shipping_carriers') {
                return $default;
            }

            return (string) json_encode([[
                'value'        => 'MyCustom',
                'label'        => 'My Custom Cargo',
                'url_template' => 'https://mycustom.example/{tracking_number}',
            ]]);
        });

        $catalog = new ShippingCarrierCatalog($settings);

        self::assertSame(
            'https://www.ups.com/track?tracknum=1Z999',
            $catalog->trackingUrl('UPS', '1Z999'),
        );
        self::assertSame(
            'https://track.example/123',
            $catalog->trackingUrl('other', 'https://track.example/123'),
        );
        self::assertSame(
            'https://mycustom.example/ABC',
            $catalog->trackingUrl('mycustom', 'ABC'),
        );

        $custom = array_values(array_filter(
            $catalog->all(),
            static fn (array $carrier): bool => strtolower((string) $carrier['value']) === 'mycustom',
        ));
        self::assertSame('mycustom', $custom[0]['value'] ?? null);
    }
}
