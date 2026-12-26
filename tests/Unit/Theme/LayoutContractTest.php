<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rules that every front-end layout and the admin layout have to keep.
 */
final class LayoutContractTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../';

    /** @return iterable<string, array{string}> */
    public static function frontLayouts(): iterable
    {
        yield 'core' => ['resources/views/layout.twig'];
        yield 'dark' => ['themes/dark/templates/layout.twig'];
        yield 'nova' => ['themes/nova/templates/layout.twig'];
        yield 'vivid' => ['themes/vivid/templates/layout.twig'];
    }

    #[DataProvider('frontLayouts')]
    public function testOperatorHtmlGetsTheCspNonce(string $file): void
    {
        $source = $this->read($file);

        foreach (['custom_header_scripts', 'custom_footer_scripts', 'advertisement_code'] as $variable) {
            self::assertStringContainsString($variable . '|csp_nonce|raw', $source);
            self::assertStringNotContainsString($variable . '|raw', $source);
        }
    }

    #[DataProvider('frontLayouts')]
    public function testLogoutUsesTheConfiguredRoute(string $file): void
    {
        self::assertStringNotContainsString("url('/logout')", $this->read($file));
    }

    #[DataProvider('frontLayouts')]
    public function testSubmenusOpenWithTheKeyboard(string $file): void
    {
        $source = $this->read($file);

        self::assertSame(
            substr_count($source, '@mouseenter="open = true"'),
            substr_count($source, '@focusin="open = true"')
        );
    }

    #[DataProvider('frontLayouts')]
    public function testEveryFlashTypeAndTheCookieNoticeAreRendered(string $file): void
    {
        $source = $this->read($file);

        self::assertStringContainsString("type == 'warning'", $source);
        self::assertStringContainsString("cookie_warning_enabled == '1' and not consent_enabled", $source);
    }

    /** An apostrophe in a translation must not end a JavaScript string. */
    public function testTranslationsInsideJavaScriptStringsAreEscaped(): void
    {
        $found = [];
        foreach (['resources/views', 'themes'] as $directory) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::ROOT . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if ($file->getExtension() !== 'twig') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (preg_match_all('/(?:confirm|alert)\(\s*\'\{\{\s*__\((?:(?!\}\}).)*\}\}/s', $source, $matches)) {
                    foreach ($matches[0] as $call) {
                        if (!str_contains($call, "|e('js')")) {
                            $found[] = $file->getFilename() . ': ' . $call;
                        }
                    }
                }
            }
        }

        self::assertSame([], $found);
    }

    public function testAdminLayoutLoadsTheEditorOnlyForPagesThatUseIt(): void
    {
        $source = $this->read('resources/views/admin/layout.twig');

        self::assertStringContainsString("{% set _load_editor = 'data-editor' in _page_content", $source);
        self::assertSame(1, substr_count($source, '{% block content %}'));
        self::assertMatchesRegularExpression(
            '/\{% if _load_editor %\}\s*\{% if assets_use_cdn %\}\s*<script[^\n]+assets\/js\/editor\.js/',
            $source
        );
    }

    private function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . $file);
    }
}
