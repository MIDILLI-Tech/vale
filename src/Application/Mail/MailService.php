<?php

declare(strict_types=1);

namespace ValeApp\Application\Mail;

use Slim\Views\Twig;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Mail\ValueObject\MailMessage;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

/**
 * Application-level mail service.
 *
 * Renders Twig mail templates and dispatches via the injected MailInterface.
 */
final class MailService
{
    public function __construct(
        private readonly MailInterface $mailer,
        private readonly Twig $twig,
        private readonly SettingsRepositoryInterface $settings,
        private readonly Translator $translator,
        private readonly ThemeManager $themeManager,
    ) {
    }

    /**
     * Send a transactional email using a Twig template.
     * Checks notification settings before sending (skips if disabled).
     * Checks for a custom DB template first, falls back to file-based template.
     *
     * @param 'customer'|'admin'                                       $recipientType Whether this goes to the customer or admin (checked against notification settings)
     * @param array<string, mixed>                                     $context
     * @param array<int, array{name: string, content: string, mime: string}> $attachments
     */
    public function sendTemplate(
        string $to,
        string $subject,
        string $template,
        array $context = [],
        ?string $fromAddress = null,
        ?string $fromName = null,
        array $attachments = [],
        ?string $locale = null,
        string $recipientType = 'customer',
    ): void {
        $cleanTemplate = str_replace('mail/', '', $template);
        $settingKey    = 'mail_notification_' . $cleanTemplate . '_' . $recipientType;
        if ($this->settings->get($settingKey, '1') !== '1') {
            return;
        }

        // Add common variables to all mail templates
        $siteName = $this->settings->get('site_name', 'Vale');
        // Shop identity for the mail footer: distance-selling confirmations have
        // to identify the trader, not just the site name.
        $context  = array_merge([
            'site_name'         => $siteName,
            'site_logo'         => $this->emailLogoUrl(),
            'vl_email_colors'   => $this->getEmailColorContext(),
            'shop_company_name' => (string) ($this->settings->get('shop_company_name', '') ?? ''),
            'shop_vat_number'   => (string) ($this->settings->get('shop_vat_number', '') ?? ''),
            'shop_email'        => (string) ($this->settings->get('shop_email', '') ?? ''),
            'shop_phone'        => (string) ($this->settings->get('shop_phone', '') ?? ''),
            'shop_address_1'    => (string) ($this->settings->get('shop_address_1', '') ?? ''),
            'shop_address_2'    => (string) ($this->settings->get('shop_address_2', '') ?? ''),
            'shop_city'         => (string) ($this->settings->get('shop_city', '') ?? ''),
            'shop_state'        => (string) ($this->settings->get('shop_state', '') ?? ''),
            'shop_postcode'     => (string) ($this->settings->get('shop_postcode', '') ?? ''),
            'shop_country'      => (string) ($this->settings->get('shop_country', '') ?? ''),
        ], $this->getEmailFlatColors(), $context);

        $originalLocale = $this->translator->getLocale();
        if ($locale) {
            $this->translator->setLocale($locale);
            $this->twig->getEnvironment()->addGlobal('locale', $locale);
        }

        try {
            // The admin screen stores overrides under the bare template name.
            $custom = $this->settings->get('mail_template_' . $cleanTemplate, '')
                ?: $this->settings->get('mail_template_' . $template, '');
            $html   = null;
            if ($custom !== '' && $custom !== null) {
                try {
                    $html = $this->twig->getEnvironment()->createTemplate($custom)->render($context);
                } catch (\Twig\Error\Error $e) {
                    // A broken override must not stop password resets or order mails.
                    error_log('[Mail] Custom template "' . $cleanTemplate . '" failed, using the default: ' . $e->getMessage());
                }
            }
            $html ??= $this->twig->getEnvironment()->render($template . '.twig', $context);
        } finally {
            if ($locale) {
                $this->translator->setLocale($originalLocale);
                $this->twig->getEnvironment()->addGlobal('locale', $originalLocale);
            }
        }

        $text = strip_tags(
            preg_replace(
                '/<script\b[^>]*>.*?<\/script>/is',
                '',
                preg_replace(
                    '/<style\b[^>]*>.*?<\/style>/is',
                    '',
                    preg_replace('/<br\s*\/?>/i', "\n", $html)
                )
            )
        );
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $message = new MailMessage(
            to:          $to,
            subject:     $subject,
            htmlBody:    $html,
            textBody:    $text,
            fromAddress: $fromAddress,
            fromName:    $fromName,
            attachments: $attachments,
        );

        $this->mailer->send($message);
    }

    /**
     * Absolute logo URL for the mail header; mail clients cannot resolve
     * root-relative paths. Empty when no logo is configured.
     */
    public function emailLogoUrl(): string
    {
        $logo = trim((string) $this->settings->get('site_logo', ''));
        if ($logo === '') {
            return '';
        }

        if (
            str_starts_with($logo, 'http://')
            || str_starts_with($logo, 'https://')
            || str_starts_with($logo, '//')
        ) {
            return $logo;
        }

        try {
            $absolute = absolute_url('/' . ltrim($logo, '/'));
        } catch (\Throwable) {
            return $logo;
        }

        if (preg_match('~^https?://~i', $absolute)) {
            return $absolute;
        }

        // APP_URL is not configured (common on dev): build the host from the
        // current request so the header still resolves, instead of shipping a
        // root-relative path that mail clients cannot fetch.
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '' || !preg_match('~^[A-Za-z0-9.\-:\[\]]+$~', $host)) {
            return $logo;
        }

        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';

        return $scheme . '://' . $host . $absolute;
    }

    /**
     * Send a pre-built MailMessage directly.
     */
    public function send(MailMessage $message): void
    {
        $this->mailer->send($message);
    }

    public function getTranslator(): Translator
    {
        return $this->translator;
    }

    /**
     * Flat email color variables for Twig templates (email-client safe:
     * rendered as literal hex, no CSS custom properties).
     *
     * Dynamically maps every theme color variable to an `email_*` key,
     * so new colors added to theme.json are automatically available.
     *
     * @return array<string, string>
     */
    public function getEmailFlatColors(): array
    {
        $colors = $this->getEmailColorContext();
        $flat   = [];

        foreach ($colors as $key => $value) {
            $flatKey          = 'email_' . ltrim(str_replace('--theme-', '', (string) $key), '-');
            $flat[$flatKey]   = $value;
        }

        return $flat;
    }
    /**
     * Get email color context — either from active theme or custom mail colors.
     */
    public function getEmailColorContext(): array
    {
        $useThemeColors = $this->settings->get('mail_use_theme_colors', '1') === '1';

        if ($useThemeColors) {
            $themeSlug    = $this->settings->get('active_theme', 'default');
            $savedRaw     = $this->settings->get('theme_' . $themeSlug . '_colors', '');
            $savedColors  = $savedRaw !== '' ? json_decode($savedRaw, true) : null;
            if (!is_array($savedColors)) {
                $savedColors = [];
            }
            $resolved = $this->themeManager->resolveColorVariables($themeSlug, $savedColors);
            return array_map(fn (array $item) => $item['value'] ?? '', $resolved);
        }

        // Custom email colors — dynamically mapped from theme color_variables schema
        $themeSlug = $this->settings->get('active_theme', 'default');
        $schema    = $this->themeManager->getColorVariablesSchema($themeSlug);
        $context   = [];

        foreach ($schema as $varName => $spec) {
            if (!is_string($varName) || !str_starts_with($varName, '--')) {
                continue;
            }
            $settingKey        = 'mail_color_' . ltrim(str_replace('--theme-', '', $varName), '-');
            $context[$varName] = $this->settings->get($settingKey, (string) ($spec['default'] ?? '#000000'));
        }

        return $context;
    }
}
