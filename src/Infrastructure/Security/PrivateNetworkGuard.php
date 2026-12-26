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
            return !self::isPublicIp($asIp);
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.localhost')
        ) {
            return true;
        }

        $addresses = self::resolve($host);
        if ($addresses === []) {
            // Resolution failed — block to be safe
            return true;
        }

        // The HTTP client may connect to any returned record, so one private
        // address is enough to refuse the host.
        foreach ($addresses as $address) {
            if (!self::isPublicIp($address)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> Every IPv4 and IPv6 address the host resolves to */
    private static function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        if ($addresses === []) {
            // Refused either way, so do not wait for a second DNS timeout.
            return [];
        }

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values($addresses);
    }

    /**
     * filter_var() misses carrier-grade NAT, benchmarking and multicast space as
     * well as IPv4 addresses embedded in IPv6 (mapped, NAT64, 6to4).
     */
    private static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        $bin = (string) inet_pton($ip);

        if (strlen($bin) === 4) {
            $long = (int) (unpack('N', $bin)[1] ?? 0);

            return ($long & 0xFFC00000) !== 0x64400000 // 100.64.0.0/10
                && ($long & 0xFFFFFF00) !== 0xC0000000 // 192.0.0.0/24
                && ($long & 0xFFFE0000) !== 0xC6120000 // 198.18.0.0/15
                && $long < 0xE0000000;                 // 224.0.0.0/4 and above
        }

        if (str_starts_with($bin, "\xff")) {
            return false; // multicast
        }

        $embedded = match (true) {
            str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")          => substr($bin, 12),
            str_starts_with($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8))   => substr($bin, 12),
            str_starts_with($bin, "\x20\x02")                                 => substr($bin, 2, 4),
            default                                                           => null,
        };

        return $embedded === null || self::isPublicIp((string) inet_ntop($embedded));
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
