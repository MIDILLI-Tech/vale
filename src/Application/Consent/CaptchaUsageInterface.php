<?php

declare(strict_types=1);

namespace ValeApp\Application\Consent;

/**
 * Reports whether a provider captcha is actually in use on this site.
 *
 * The consent banner needs that answer to decide whether the spam protection
 * category is worth offering, and content saves feed it back so the answer
 * stays current without scanning the database on every request.
 */
interface CaptchaUsageInterface
{
    public function usesProviderCaptcha(): bool;

    /**
     * Records the content of a post/page that was just saved.
     */
    public function noteContent(?string $body): void;

    /**
     * Drops the cached answer after a change that can affect it.
     */
    public function invalidate(): void;
}
