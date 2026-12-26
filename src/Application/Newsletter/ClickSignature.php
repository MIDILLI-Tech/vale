<?php

declare(strict_types=1);

namespace ValeApp\Application\Newsletter;

/**
 * Signs click-tracking targets so the public redirect endpoint only forwards
 * to external URLs that this installation put into an email itself.
 */
final class ClickSignature
{
    /** Empty when no APP_KEY is configured; links are then left unsigned. */
    public static function sign(string $url): string
    {
        $key = (string) ($_ENV['APP_KEY'] ?? (getenv('APP_KEY') ?: ''));

        return $key === '' ? '' : substr(hash_hmac('sha256', 'newsletter-click|' . $url, $key), 0, 32);
    }

    public static function isValid(string $url, string $signature): bool
    {
        $expected = self::sign($url);

        return $expected !== '' && hash_equals($expected, $signature);
    }

    /** Rewrites one HTML-escaped href value into a tracked, signed link. */
    public static function trackedHref(string $trackClickBase, string $escapedUrl): string
    {
        $url       = html_entity_decode($escapedUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $signature = self::sign($url);

        return $trackClickBase . '?url=' . urlencode($url) . ($signature !== '' ? '&amp;s=' . $signature : '');
    }
}
