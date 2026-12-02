<?php

declare(strict_types=1);

namespace ValeApp\Application\Consent;

/**
 * Decides which captcha a visitor actually gets.
 *
 * While the consent banner is enabled, provider captchas that store cookies
 * (hCaptcha, reCAPTCHA, Turnstile) never render before the visitor accepted
 * the functional category. What a visitor who declines sees is controlled
 * separately: the local math challenge plus honeypot when the fallback is on,
 * or an explicit consent-required notice when it is off. Either way no
 * provider script loads without a choice.
 *
 * The gate is bound once per request by ConsentMiddleware; render and
 * validation both read it through ::effectiveType(), so they can never
 * disagree about which challenge was shown.
 */
final class CaptchaConsentGate
{
    public const BLOCKED = 'blocked';

    private const PROVIDERS = ['hcaptcha', 'recaptcha', 'turnstile'];

    /** null = gating is off, the configured provider is used as is. */
    private static ?bool $providerAllowed = null;

    private static bool $fallbackEnabled = true;

    public static function configure(?bool $providerAllowed, bool $fallbackEnabled = true): void
    {
        self::$providerAllowed = $providerAllowed;
        self::$fallbackEnabled = $fallbackEnabled;
    }

    public static function isGating(): bool
    {
        return self::$providerAllowed !== null;
    }

    public static function providerAllowed(): bool
    {
        return self::$providerAllowed !== false;
    }

    /**
     * Without Functional consent, visitors get the math challenge when this is
     * on and a consent-required notice when it is off.
     */
    public static function fallbackEnabled(): bool
    {
        return self::$fallbackEnabled;
    }

    /**
     * Captcha type to render and validate for the configured one.
     */
    public static function effectiveType(string $configured): string
    {
        $type = strtolower(trim($configured));

        if (self::$providerAllowed === false && in_array($type, self::PROVIDERS, true)) {
            return self::$fallbackEnabled ? 'math' : self::BLOCKED;
        }

        return $type;
    }

    /**
     * True when the visitor sees the local math challenge instead of the
     * configured provider — used to add the honeypot field and word the hint.
     */
    public static function isFallback(string $configured): bool
    {
        $type = strtolower(trim($configured));

        return in_array($type, self::PROVIDERS, true) && self::effectiveType($type) === 'math';
    }

    /**
     * True when the form must not render at all until the visitor accepts the
     * spam protection category (fallback switched off).
     */
    public static function isBlocked(string $configured): bool
    {
        $type = strtolower(trim($configured));

        return in_array($type, self::PROVIDERS, true) && self::effectiveType($type) === self::BLOCKED;
    }
}
