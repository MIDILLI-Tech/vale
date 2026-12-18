<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Security;

/**
 * Blocks outbound requests to private/internal/reserved network targets.
 * Shared by webhooks and any feature that fetches user-supplied URLs.
 *
 * Hostnames listed in the TRUSTED_OUTBOUND_HOSTS environment variable
 * (comma-separated, exact host match) are exempt from the private-network
 * block. Use it for first-party endpoints that resolve to a LAN address
 * through split-horizon DNS or a local hosts/router rule.
 */
final class PrivateNetworkGuard
{
    public static function isPrivateHost(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if ($host === null || $host === false || $host === '') {
            return true;
        }
        $host = strtolower(rtrim(ltrim(rtrim($host, ']'), '['), '.'));
        if ($host === '') {
            return true;
        }

        if (self::isTrustedHost($host)) {
            return false;
        }

        $asIp = filter_var($host, FILTER_VALIDATE_IP);
        if ($asIp !== false) {
            return !filter_var($asIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.localhost')
        ) {
            return true;
        }

        $resolved = gethostbyname($host);
        if ($resolved === $host) {
            // Resolution failed — block to be safe
            return true;
        }
        return !filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    private static function isTrustedHost(string $host): bool
    {
        foreach (self::trustedHosts() as $trusted) {
            if ($host === $trusted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hostnames allowlisted through TRUSTED_OUTBOUND_HOSTS. Entries are
     * normalized to lowercase hostnames; a full URL entry is accepted too.
     *
     * @return list<string>
     */
    public static function trustedHosts(): array
    {
        $raw = function_exists('env')
            ? env('TRUSTED_OUTBOUND_HOSTS', '')
            : getenv('TRUSTED_OUTBOUND_HOSTS');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $hosts = [];
        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '://')) {
                $parsed = parse_url($entry, PHP_URL_HOST);
                $entry  = is_string($parsed) ? $parsed : '';
            }
            $entry = strtolower(rtrim(ltrim(rtrim($entry, ']'), '['), '.'));
            if ($entry !== '') {
                $hosts[] = $entry;
            }
        }

        return array_values(array_unique($hosts));
    }
}
