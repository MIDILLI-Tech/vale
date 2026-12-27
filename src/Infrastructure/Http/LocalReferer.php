<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Turns the Referer header into a local path to return to. A foreign or
 * malformed referer yields null, so it can never become an open redirect.
 */
final class LocalReferer
{
    public static function path(ServerRequestInterface $request): ?string
    {
        $referer = trim($request->getHeaderLine('Referer'));
        if ($referer === '' || preg_match('/[\x00-\x1f\x7f]/', $referer) === 1) {
            return null;
        }

        if (!str_starts_with($referer, '/')) {
            $parts = parse_url($referer);
            if ($parts === false
                || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                || !self::isOwnHost($request, $parts['host'] ?? '')
            ) {
                return null;
            }
            $referer = ($parts['path'] ?? '/') . (($parts['query'] ?? '') !== '' ? '?' . $parts['query'] : '');
        }

        return str_starts_with($referer, '/') && !str_starts_with($referer, '//') && !str_contains($referer, '\\')
            ? $referer
            : null;
    }

    /** Like path(), but only for pages of the admin panel. */
    public static function adminPath(ServerRequestInterface $request): ?string
    {
        $path = self::path($request);
        $base = rtrim(admin_url(), '/');

        return $path !== null
            && !str_contains($path, '/..')
            && preg_match('#^' . preg_quote($base, '#') . '(?:[/?]|$)#', $path) === 1
            ? $path
            : null;
    }

    private static function isOwnHost(ServerRequestInterface $request, string $host): bool
    {
        $own = $request->getUri()->getHost();
        if ($own === '') {
            $own = (string) parse_url((string) env('APP_URL', ''), PHP_URL_HOST);
        }

        return $own !== '' && strcasecmp($own, $host) === 0;
    }
}
