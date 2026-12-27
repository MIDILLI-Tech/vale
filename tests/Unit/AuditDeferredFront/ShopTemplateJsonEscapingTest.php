<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredFront;

use PHPUnit\Framework\TestCase;

final class ShopTemplateJsonEscapingTest extends TestCase
{
    public function testShopIndexJsonPayloadsUseHexEscaping(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/views/shop/index.twig');

        self::assertStringNotContainsString('formattedProducts|json_encode|raw', $template);
        self::assertStringNotContainsString('filters|json_encode)|raw', $template);
        self::assertStringContainsString("JSON_HEX_TAG", $template);
        self::assertStringContainsString("JSON_HEX_AMP", $template);
        self::assertStringContainsString("JSON_HEX_APOS", $template);
        self::assertStringContainsString("JSON_HEX_QUOT", $template);
    }

    public function testProductVariationsJsonUsesHexEscaping(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/views/shop/product.twig');

        self::assertStringNotContainsString('variations|json_encode|raw', $template);
        self::assertStringContainsString("JSON_HEX_TAG", $template);
        self::assertStringContainsString("JSON_HEX_QUOT", $template);
    }
}
