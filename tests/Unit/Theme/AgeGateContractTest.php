<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Theme;

use PHPUnit\Framework\TestCase;

/**
 * The shopfront age gate must appear on every theme's product page. Only the
 * templates that actually override `shop/product.twig` carry the markup
 * themselves — the Twig path stack falls back from the active theme to its
 * parent and finally to `resources/views`, so dark and vivid inherit the core
 * gate while nova needs its own copy.
 *
 * The "No, take me back" link points at `routing_shop_prefix`, which
 * `config/services.php` normalizes to `/<setting>`; an empty setting therefore
 * resolves to `/` and lands on the homepage.
 */
final class AgeGateContractTest extends TestCase
{
    private const GATE_MARKERS = [
        'id="vl-age-gate"',
        'id="vl-age-yes"',
        'vl_age_ok',
        '{{ url(routing_shop_prefix) }}',
    ];

    public function testCoreProductPageShipsTheAgeGate(): void
    {
        $this->assertGate('resources/views/shop/product.twig');
    }

    public function testEveryProductPageOverrideShipsTheAgeGate(): void
    {
        $overrides = glob($this->root() . '/themes/*/templates/shop/product.twig') ?: [];

        self::assertNotEmpty($overrides, 'Expected at least one theme to override the product page');

        foreach ($overrides as $path) {
            $this->assertGateFile($path);
        }
    }

    public function testThemesWithoutAnOverrideInheritTheCoreGate(): void
    {
        // A theme that starts overriding the product page must copy the gate
        // into that file — the fallback no longer applies to it.
        foreach (['dark', 'vivid'] as $theme) {
            self::assertFileDoesNotExist(
                $this->root() . '/themes/' . $theme . '/templates/shop/product.twig',
                sprintf('%s overrides the product page: it needs the age gate markup there too', $theme)
            );
        }
    }

    private function assertGate(string $path): void
    {
        $this->assertGateFile($this->root() . '/' . $path);
    }

    private function assertGateFile(string $file): void
    {
        self::assertFileExists($file);

        $source = (string) file_get_contents($file);

        foreach (self::GATE_MARKERS as $marker) {
            self::assertStringContainsString($marker, $source, sprintf('%s: missing %s', $file, $marker));
        }
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
