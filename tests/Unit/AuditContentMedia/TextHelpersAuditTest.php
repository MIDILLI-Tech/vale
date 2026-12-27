<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditContentMedia;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Content\GhostAssetExtractor;
use ValeApp\Infrastructure\Content\MiniMarkdown;

final class TextHelpersAuditTest extends TestCase
{
    public function testMiniMarkdownDoesNotCorruptLinkUrlsContainingUnderscores(): void
    {
        $html = MiniMarkdown::render('[Docs](https://example.com/a_b_c)');

        self::assertStringContainsString('href="https://example.com/a_b_c"', $html);
        self::assertStringNotContainsString('<em>', $html);
    }

    public function testMiniMarkdownDoesNotCorruptLinkUrlsContainingAsterisks(): void
    {
        $html = MiniMarkdown::render('[Search](https://example.com/q*star*end)');

        self::assertStringContainsString('href="https://example.com/q*star*end"', $html);
        self::assertStringNotContainsString('<em>', $html);
    }

    public function testMiniMarkdownDoesNotItaliciseIntraWordUnderscores(): void
    {
        $html = MiniMarkdown::render('Use snake_case_name here');

        self::assertStringContainsString('snake_case_name', $html);
        self::assertStringNotContainsString('<em>', $html);
    }

    public function testGhostAssetExtractorIgnoresDataUriFragmentsInSrcset(): void
    {
        $urls = GhostAssetExtractor::extractImageUrls([
            'html' => '<img src="https://cdn.example/hero.jpg" '
                . 'srcset="data:image/png;base64,AAAA 1x, https://cdn.example/hero-2x.jpg 2x">',
        ]);

        self::assertNotContains('AAAA', $urls);
        self::assertContains('https://cdn.example/hero.jpg', $urls);
        self::assertContains('https://cdn.example/hero-2x.jpg', $urls);
    }
}
