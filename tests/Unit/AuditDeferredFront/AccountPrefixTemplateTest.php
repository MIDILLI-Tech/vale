<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredFront;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class AccountPrefixTemplateTest extends TestCase
{
    private function twig(array $globals): Environment
    {
        $loader = new ChainLoader([
            new ArrayLoader([
                'layout.twig' => '{% block title %}{% endblock %}{% block meta_description %}{% endblock %}{% block content %}{% endblock %}{% block scripts %}{% endblock %}',
            ]),
            new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'),
        ]);

        $twig = new Environment($loader);
        $twig->addFunction(new TwigFunction('__', static fn (string $text, array $params = []): string => strtr($text, $params)));
        $twig->addFunction(new TwigFunction('url', static fn (string $path = ''): string => '/' . ltrim($path, '/')));
        $twig->addFunction(new TwigFunction('csrf_field', static fn (): string => '<input type="hidden" name="_csrf_token" value="t">'));
        $twig->addFunction(new TwigFunction('avatar_url', static fn (?string $avatar): string => ''));
        $twig->addFunction(new TwigFunction('locale_name', static fn (string $code): string => $code));

        foreach ($globals as $name => $value) {
            $twig->addGlobal($name, $value);
        }

        return $twig;
    }

    public function testProfileAndTwoFactorTemplatesUseConfiguredAccountPrefix(): void
    {
        $twig = $this->twig([
            'routing_account_prefix' => '/hesabim',
            'routing_logout_prefix'  => '/cikis',
            'seo_title_separator'    => '|',
            'site_name'              => 'Vale',
            'csp_nonce'              => 'nonce',
            'shop_enabled'           => false,
            'subscriptions_enabled'  => false,
            'all_locales'            => ['en' => 'English'],
            'avatar_max_kb'          => 1024,
            'settings'               => [
                'enable_email_change'           => '1',
                'user_profiles_enabled'         => '0',
                'gdpr_download_enabled'         => '0',
                'gdpr_account_deletion_enabled' => '1',
                'two_factor_enabled_global'     => '1',
                'two_factor_forced_global'      => '0',
            ],
        ]);

        $user = [
            'name'              => 'Test User',
            'email'             => 'user@example.com',
            'avatar'            => null,
            'locale'            => 'en',
            'emailVerifiedAt'   => null,
            'displayName'       => '',
            'bio'               => '',
            'twoFactorEnabled'  => true,
        ];

        $profile = $twig->render('account/profile.twig', ['user' => $user, 'active_tab' => 'profile']);
        self::assertStringContainsString('/hesabim/verify-email/resend', $profile);
        self::assertStringContainsString('/hesabim/two-factor/disable', $profile);
        self::assertStringNotContainsString('/account/', $profile);

        $profileWithout2fa = $twig->render('account/profile.twig', [
            'user'       => array_merge($user, ['twoFactorEnabled' => false]),
            'active_tab' => 'profile',
        ]);
        self::assertStringContainsString('/hesabim/two-factor/setup', $profileWithout2fa);
        self::assertStringNotContainsString('/account/', $profileWithout2fa);

        $setup = $twig->render('account/two-factor-setup.twig', [
            'two_factor_force'   => false,
            'two_factor_qr_code' => 'data:image/png;base64,AA==',
            'two_factor_secret'  => 'SECRET',
        ]);
        self::assertStringContainsString('/hesabim/two-factor/enable', $setup);
        self::assertStringContainsString('/hesabim/profile', $setup);
        self::assertStringNotContainsString('/account/', $setup);

        $confirmed = $twig->render('account/two-factor-confirmed.twig', [
            'two_factor_new_codes' => ['CODE-1'],
        ]);
        self::assertStringContainsString('/hesabim/profile', $confirmed);
        self::assertStringNotContainsString('/account/', $confirmed);
    }
}
