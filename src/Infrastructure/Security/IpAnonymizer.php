<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Security;

final class IpAnonymizer
{
    public const MODE_REMOVE = 'remove';
    public const MODE_MASK   = 'mask';
    public const MODE_FULL   = 'full';

    public function anonymize(?string $ip, string $mode = self::MODE_MASK): ?string
    {
        if ($ip === null || $ip === '' || $mode === self::MODE_REMOVE) {
            return null;
        }

        if ($mode === self::MODE_FULL) {
            return $ip;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts    = explode('.', $ip);
            $parts[3] = '***';
            return implode('.', $parts);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // The lower 64 bits identify the device and the /64 the household, so
            // only the /48 prefix may survive masking.
            $groups = str_split(bin2hex((string) inet_pton($ip)), 4);

            return implode(':', array_slice($groups, 0, 3)) . ':****';
        }

        return null;
    }
}
