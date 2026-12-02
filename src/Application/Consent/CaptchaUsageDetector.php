<?php

declare(strict_types=1);

namespace ValeApp\Application\Consent;

use Doctrine\DBAL\Connection;
use Psr\SimpleCache\CacheInterface;
use ValeApp\Domain\Form\Repository\FormRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

/**
 * Works out whether a provider captcha (hCaptcha, reCAPTCHA, Turnstile) is
 * actually used somewhere on this site.
 *
 * Saved API keys alone are not usage — an operator may paste test keys and use
 * the type nowhere. The checks run cheapest first (settings, form builder) and
 * only fall back to scanning content for the newsletter shortcode; the answer
 * is cached for the data-cache TTL and dropped again on content/form saves.
 */
final class CaptchaUsageDetector implements CaptchaUsageInterface
{
    private const USAGE_KEY   = 'consent_captcha_usage';
    private const CONTENT_KEY = 'consent_captcha_content';

    /**
     * The content scan is the only expensive step, so it gets its own ceiling
     * (a day) instead of following the shorter data-cache TTL.
     */
    private const CONTENT_TTL = 86400;

    /**
     * @var array<string, array{site: string, secret: string}>
     */
    private const PROVIDER_KEYS = [
        'hcaptcha'  => ['site' => 'hcaptcha_site_key', 'secret' => 'hcaptcha_secret_key'],
        'recaptcha' => ['site' => 'recaptcha_site_key', 'secret' => 'recaptcha_secret_key'],
        'turnstile' => ['site' => 'turnstile_site_key', 'secret' => 'turnstile_secret_key'],
    ];

    /**
     * Captcha types chosen per module. The newsletter shortcode and the form
     * builder carry their own type, so they are checked separately.
     */
    private const SETTING_KEYS = [
        'login_captcha_type',
        'register_captcha_type',
        'comment_captcha_type',
        'review_captcha_type',
    ];

    private const SHORTCODE_PATTERN = '/\[newsletter_form\b[^\]]*?\bcaptcha\s*=\s*["\']?(hcaptcha|recaptcha|turnstile)\b/i';

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly FormRepositoryInterface $forms,
        private readonly Connection $db,
        private readonly CacheInterface $cache,
    ) {
    }

    public function usesProviderCaptcha(): bool
    {
        if (!$this->providerConfigured()) {
            return false;
        }

        $cached = $this->cache->get(self::USAGE_KEY);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $used = $this->settingsUseProvider()
            || $this->formsUseProvider()
            || $this->contentUsesProvider();

        $this->cache->set(self::USAGE_KEY, $used);

        return $used;
    }

    public function noteContent(?string $body): void
    {
        if ($this->providerConfigured() && $this->shortcodeUsesProvider((string) $body)) {
            $this->cache->set(self::USAGE_KEY, true);

            return;
        }

        $this->cache->delete(self::USAGE_KEY);
    }

    public function invalidate(): void
    {
        $this->cache->delete(self::USAGE_KEY);
        $this->cache->delete(self::CONTENT_KEY);
    }

    private function providerConfigured(): bool
    {
        foreach (self::PROVIDER_KEYS as $keys) {
            if ($this->keysConfigured($keys['site'], $keys['secret'])) {
                return true;
            }
        }

        return false;
    }

    private function settingsUseProvider(): bool
    {
        foreach (self::SETTING_KEYS as $key) {
            $type = strtolower(trim((string) ($this->settings->get($key, 'none') ?? 'none')));

            if ($this->providerReady($type)) {
                return true;
            }
        }

        return false;
    }

    private function formsUseProvider(): bool
    {
        foreach ($this->forms->findAll() as $form) {
            if (!$form->isEnabled()) {
                continue;
            }

            if ($this->providerReady(strtolower(trim($form->getCaptchaType())))) {
                return true;
            }
        }

        return false;
    }

    private function contentUsesProvider(): bool
    {
        $cached = $this->cache->get(self::CONTENT_KEY);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $used = $this->scanContent();
        $this->cache->set(self::CONTENT_KEY, $used, self::CONTENT_TTL);

        return $used;
    }

    private function scanContent(): bool
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT body FROM ' . VL_DB_PREFIX . 'posts WHERE body LIKE ?',
            ['%[newsletter_form%'],
        );

        foreach ($rows as $row) {
            if ($this->shortcodeUsesProvider((string) ($row['body'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    private function shortcodeUsesProvider(string $body): bool
    {
        return $body !== ''
            && str_contains($body, 'newsletter_form')
            && preg_match(self::SHORTCODE_PATTERN, $body) === 1;
    }

    private function providerReady(string $type): bool
    {
        if (!isset(self::PROVIDER_KEYS[$type])) {
            return false;
        }

        $keys = self::PROVIDER_KEYS[$type];

        return $this->keysConfigured($keys['site'], $keys['secret']);
    }

    private function keysConfigured(string $siteKey, string $secretKey): bool
    {
        return trim((string) ($this->settings->get($siteKey, '') ?? ''))   !== ''
            && trim((string) ($this->settings->get($secretKey, '') ?? '')) !== '';
    }
}
