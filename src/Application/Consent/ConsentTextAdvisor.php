<?php

declare(strict_types=1);

namespace ValeApp\Application\Consent;

use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

/**
 * Works out what actually loads on this site and proposes honest wording.
 *
 * The sentences are complete, translatable strings rather than fragments, so
 * the generated text keeps its grammar in every language. Translation happens
 * at render time; this class stays free of the translator.
 */
final class ConsentTextAdvisor
{
    private const SCRIPT_KEYS = ['custom_header_scripts', 'custom_footer_scripts'];

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly ?CaptchaUsageInterface $captchaUsage = null,
    ) {
    }

    /**
     * Whether a provider captcha is actually used anywhere on this site.
     *
     * Saved keys alone do not count: the detector checks the module settings,
     * enabled form builder forms and newsletter shortcodes in content, so an
     * operator who pastes keys without using the captcha is not asked about it.
     */
    public function mayLoadProviderCaptcha(): bool
    {
        return $this->captchaUsage?->usesProviderCaptcha() ?? false;
    }

    public function usesAdvertising(): bool
    {
        $enabled = ($this->settings->get('advertisement_enabled', '0') ?? '0') === '1';
        $code    = trim((string) ($this->settings->get('advertisement_code', '') ?? ''));

        return $enabled && $code !== '';
    }

    /**
     * Comment embeds that set their own cookies and may share data for
     * advertising. Giscus is excluded: it is a cookieless GitHub Discussions
     * frontend, so a click-to-load card is enough there.
     */
    public function usesThirdPartyCommentAds(): bool
    {
        $system = strtolower(trim((string) ($this->settings->get('comment_system', 'local') ?? 'local')));

        return in_array($system, ['disqus', 'facebook'], true);
    }

    /**
     * Consent categories assigned to non-empty script blocks.
     *
     * @return list<string>
     */
    public function scriptCategories(): array
    {
        $categories = [];

        foreach (self::SCRIPT_KEYS as $key) {
            if (trim((string) ($this->settings->get($key, '') ?? '')) === '') {
                continue;
            }

            $category     = strtolower(trim((string) ($this->settings->get($key . '_category', '') ?? '')));
            $categories[] = $category === '' ? 'unclassified' : $category;
        }

        return array_values(array_unique($categories));
    }

    public function consentEnabled(): bool
    {
        return ($this->settings->get('consent_enabled', '0') ?? '0') === '1';
    }

    /**
     * Whether a visitor who declines captcha consent gets the math challenge
     * instead of a consent-required notice.
     */
    public function captchaFallbackEnabled(): bool
    {
        return ($this->settings->get('consent_gate_captcha', '0') ?? '0') === '1';
    }

    /**
     * The spam protection category only matters while the banner can be shown
     * and a provider captcha can actually load somewhere on the site.
     */
    public function requiresCaptcha(): bool
    {
        return $this->consentEnabled() && $this->mayLoadProviderCaptcha();
    }

    public function hasUnclassifiedScripts(): bool
    {
        return in_array('unclassified', $this->scriptCategories(), true);
    }

    /**
     * Optional categories that actually carry something on this site.
     *
     * @return list<string>
     */
    public function activeCategories(): array
    {
        $categories = $this->scriptCategories();

        if ($this->usesAdvertising() || $this->usesThirdPartyCommentAds()) {
            $categories[] = 'marketing';
        }

        // Provider captchas unlock through their own category. It is offered
        // even when the captcha only appears inside content (form builder,
        // newsletter shortcode) and the settings sniff above cannot see it —
        // otherwise the category would never be offered and forms would stay
        // on the math fallback (or blocked) forever.
        if ($this->requiresCaptcha()) {
            $categories[] = 'captcha';
        }

        return array_values(array_intersect(
            ['captcha', 'functional', 'analytics', 'marketing'],
            $categories,
        ));
    }

    public function hasThirdPartyServices(): bool
    {
        return $this->mayLoadProviderCaptcha()
            || $this->usesAdvertising()
            || $this->usesThirdPartyCommentAds()
            || $this->scriptCategories() !== [];
    }

    /**
     * Sentences for the consent banner, used when the operator leaves the
     * custom text empty.
     *
     * @return list<string>
     */
    public function bannerSentences(): array
    {
        $sentences = [__('We use technically necessary cookies to run this site.')];

        if ($this->mayLoadProviderCaptcha()) {
            // Without a banner there is nothing to wait for, so the provider
            // renders with the form and the text has to say so.
            if (!$this->consentEnabled()) {
                $sentences[] = __('Spam protection services on forms load before you choose.');
            } elseif ($this->captchaFallbackEnabled()) {
                $sentences[] = __('Spam protection services are loaded only with your consent. A simple math question is used otherwise.');
            } else {
                $sentences[] = __('Spam protection services are loaded only with your consent. Forms that need them stay disabled until you accept spam protection cookies.');
            }
        }

        foreach ($this->activeCategories() as $category) {
            if ($category === 'captcha') {
                continue;
            }

            $sentences[] = match ($category) {
                'functional' => __('Functional services that store your preferences are loaded only with your consent.'),
                'analytics'  => __('Analytics services are loaded only with your consent.'),
                'marketing'  => __('Marketing and advertising services are loaded only with your consent.'),
                default      => '',
            };
        }

        // Named only when one of the cookie-setting comment systems is active;
        // the provider itself is not named.
        if ($this->usesThirdPartyCommentAds()) {
            $sentences[] = __('Comments need a third-party service, which loads only with your consent.');
        }

        $sentences = array_values(array_filter($sentences));

        if ($this->hasUnclassifiedScripts()) {
            $sentences[] = __('Additional third-party services are loaded on this site.');
        }

        if (count($sentences) > 1) {
            $sentences[] = __('You can change or withdraw your choice at any time.');
        }

        return $sentences;
    }

    /**
     * Sentences for the simple notice shown while the consent module is off.
     *
     * @return list<string>
     */
    public function noticeSentences(): array
    {
        if (!$this->hasThirdPartyServices()) {
            return [__('We use only technically necessary cookies.')];
        }

        $sentences = [__('This site uses third-party services that may store information on your device.')];

        if ($this->mayLoadProviderCaptcha()) {
            $sentences[] = __('Spam protection is active on forms.');
        }

        if ($this->usesAdvertising()) {
            $sentences[] = __('Advertising services are active on this site.');
        }

        if ($this->usesThirdPartyCommentAds()) {
            $sentences[] = __('Third-party comment services are active on this site.');
        }

        return $sentences;
    }
}
