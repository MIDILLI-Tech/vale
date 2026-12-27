<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Security\HtmlSanitizer;

final class HtmlSanitizerTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function dangerousMarkup(): array
    {
        return [
            'script'            => ['<p>a</p><script>x()</script>', '<p>a</p>'],
            'event handler'     => ['<img src="/a.png" onerror="x()">', '<img src="/a.png">'],
            'script address'    => ['<a href="java&#9;script:x()">a</a>', '<a>a</a>'],
            'alpine'            => ['<div x-data="x()" @click="x()" :class="x()">a</div>', '<div>a</div>'],
            'inline document'   => ['<iframe srcdoc="<script>x()</script>"></iframe>', ''],
            'data address'      => ['<a href="data:text/html,x">a</a>', '<a>a</a>'],
            'svg'               => ['<svg><script>x()</script></svg><p>a</p>', '<p>a</p>'],
            'unknown element'   => ['<blink>a</blink>', 'a'],
            'form'              => ['<form action="https://evil.example"><input name="p"></form>', ''],
        ];
    }

    #[DataProvider('dangerousMarkup')]
    public function testDangerousMarkupIsRemoved(string $html, string $expected): void
    {
        self::assertSame($expected, (new HtmlSanitizer())->sanitize($html));
    }

    public function testEditorMarkupStaysAsItIs(): void
    {
        $html = '<h2 style="text-align: center">Title</h2><p>A &amp; B <strong>bold</strong> <a href="/x" target="_blank">link</a></p>'
            . '<table><tbody><tr><td style="background-color: #fff">1</td></tr></tbody></table>'
            . '<p>[gallery ids=&quot;1,2&quot;]</p><iframe src="https://www.youtube.com/embed/abc"></iframe>';

        self::assertSame($html, (new HtmlSanitizer())->sanitize($html));
    }

    public function testOnlyPeopleWhoMayEditTheSettingsAreTrusted(): void
    {
        self::assertTrue(HtmlSanitizer::isTrusted('super_admin', []));
        self::assertTrue(HtmlSanitizer::isTrusted('custom', ['settings.edit']));
        self::assertFalse(HtmlSanitizer::isTrusted('editor', ['posts.publish', 'pages.publish']));
    }
}
