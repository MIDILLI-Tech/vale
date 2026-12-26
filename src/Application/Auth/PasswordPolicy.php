<?php

declare(strict_types=1);

namespace ValeApp\Application\Auth;

/**
 * One password rule set for registration, reset and profile changes.
 */
final class PasswordPolicy
{
    /** bcrypt ignores everything after byte 72, so longer input would be silently truncated. */
    public const MAX_BYTES = 72;

    /** @return string|null Translated reason the password is refused, or null when it is acceptable */
    public static function violation(string $password, int $minLength = 8): ?string
    {
        if (strlen($password) < $minLength) {
            return __('Password must be at least :min characters.', [':min' => (string) $minLength]);
        }

        if (strlen($password) > self::MAX_BYTES) {
            return __('Password must not be longer than :max bytes.', [':max' => (string) self::MAX_BYTES]);
        }

        // password_hash() throws on NUL bytes.
        if (
            str_contains($password, "\0")
            || preg_match('/^(?=.*\d)(?=.*[a-z])(?=.*[A-Z])(?=.*\W).+$/sD', $password) !== 1
        ) {
            return __('Password must include at least one uppercase letter, one lowercase letter, one number, and one special character.');
        }

        return null;
    }
}
