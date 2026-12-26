<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Markup;

/**
 * Flash messages may carry links ("Go to cart"), so every layout has to print
 * them as markup; the values inside them are escaped where they are built.
 */
final class FlashMessageMarkupTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function layoutProvider(): array
    {
        return [
            'core'  => ['resources/views/layout.twig'],
            'dark'  => ['themes/dark/templates/layout.twig'],
            'nova'  => ['themes/nova/templates/layout.twig'],
            'vivid' => ['themes/vivid/templates/layout.twig'],
            'admin' => ['resources/views/admin/layout.twig'],
        ];
    }

    #[DataProvider('layoutProvider')]
    public function testLinksInFlashMessagesStayClickable(string $layout): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $layout);
        self::assertSame(1, preg_match('/\{% for message in messages %\}.*?(\{\{\s*message\b[^}]*\}\})/s', $source, $match));

        $twig = new Environment(new ArrayLoader(['flash' => $match[1]]), ['autoescape' => 'html']);
        $link = 'Product added to cart. <a href="/cart" class="underline">Go to cart</a>.';

        // FlashMiddleware publishes each message as Markup.
        self::assertSame($link, $twig->render('flash', ['message' => new Markup($link, 'UTF-8')]));
    }
}
