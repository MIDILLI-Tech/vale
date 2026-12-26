<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Front;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use ValeApp\Application\Consent\ConsentService;
use ValeApp\Application\Consent\ConsentState;
use ValeApp\Domain\Consent\Repository\ConsentRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

/**
 * Renders the real comments partials and checks the gate each provider gets
 * for every combination of comment system and consent decision.
 *
 * Only the template helpers that take no part in the decision are stubbed; the
 * consent contract (config/consent.php + ConsentService::isAllowed) is the
 * production implementation.
 */
#[CoversNothing]
final class CommentConsentMatrixTest extends TestCase
{
    private const NONE    = 'none';
    private const LOAD    = 'load';
    private const CONSENT = 'consent';

    private static ?Environment $twig = null;

    /** @var array<string, string> */
    private static array $partials = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 3);

        $loader = new FilesystemLoader();
        $loader->addPath($root . '/resources/views');
        $loader->addPath($root . '/themes/nova/templates');

        $twig = new Environment($loader, ['cache' => false]);

        $twig->addFunction(new TwigFunction('__', static function (string $text, array $replacements = []): string {
            foreach ($replacements as $search => $value) {
                $text = str_replace((string) $search, (string) $value, $text);
            }

            return $text;
        }, ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('url', static fn (string $path): string => $path));
        $twig->addFunction(new TwigFunction('csrf_field', static fn (): string => '<input type="hidden" name="_csrf_token" value="token">'));
        $twig->addFunction(new TwigFunction('user_public_name', static fn (int $id): string => 'User ' . $id));
        $twig->addFunction(new TwigFunction('user_avatar_url', static fn (int $id): string => ''));
        $twig->addFunction(new TwigFunction('consent_allowed', static function (string $category) use ($twig): bool {
            return $twig->getGlobals()['__consent']->isAllowed($category);
        }));
        $twig->addFilter(new TwigFilter('csp_nonce', static fn (string $value): string => $value));

        $referenceData = require $root . '/config/reference-data.php';

        $twig->addGlobal('csp_nonce', 'test-nonce');
        $twig->addGlobal('media_embeds', $referenceData['media_embeds'] ?? []);

        self::$twig     = $twig;
        self::$partials = [
            'core' => $root . '/resources/views/partials/comments.twig',
            'nova' => $root . '/themes/nova/templates/partials/comments.twig',
        ];
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: list<string>|null, 3: string, 4: string}>
     */
    public static function combinationProvider(): array
    {
        $rows = [];

        $add = static function (
            string $system,
            bool $bannerOn,
            ?array $accepted,
            string $expected,
            string $configured = 'marketing',
        ) use (&$rows): void {
            $key = sprintf(
                '%s/banner-%s/%s%s',
                $system,
                $bannerOn ? 'on' : 'off',
                $accepted   === null ? 'undecided' : implode('+', $accepted),
                $configured === 'marketing' ? '' : '/offers-' . $configured,
            );

            $rows[$key] = [$system, $bannerOn, $accepted, $expected, $configured];
        };

        foreach ([false, true] as $bannerOn) {
            $add('local', $bannerOn, null, self::NONE);
            $add('local', $bannerOn, ['necessary', 'marketing'], self::NONE);
            $add('giscus', $bannerOn, null, self::LOAD);
            $add('giscus', $bannerOn, ['necessary'], self::LOAD);
            $add('giscus', $bannerOn, ['necessary', 'marketing'], self::LOAD);
        }

        // Banner off: nothing is gated, a previous decision is irrelevant.
        $add('disqus', false, null, self::LOAD);
        $add('disqus', false, ['necessary', 'marketing'], self::LOAD);

        // Retired by Meta: a leftover setting renders nothing at all.
        $add('facebook', false, null, self::NONE);
        $add('facebook', true, ['necessary', 'marketing'], self::NONE);

        // Banner on: the cookie-setting system waits for marketing.
        foreach (['disqus'] as $system) {
            $add($system, true, null, self::CONSENT);
            $add($system, true, ['necessary', 'marketing'], self::LOAD);

            // Accepting everything cannot help when marketing is not offered.
            $add($system, true, ['necessary', 'marketing'], self::CONSENT, 'functional');
        }

        return $rows;
    }

    /**
     * @param list<string>|null $accepted
     */
    #[DataProvider('combinationProvider')]
    public function testEachProviderGateMatchesTheConsentDecision(
        string $system,
        bool $bannerOn,
        ?array $accepted,
        string $expected,
        string $configured,
    ): void {
        $consent = $this->createConsent($bannerOn, $accepted, $configured);
        $context = $this->context($system, $bannerOn, $consent);

        foreach (self::$partials as $theme => $path) {
            $html = $this->render($path, $context);
            $case = sprintf('%s/%s', $theme, $system);

            if ($expected === self::NONE) {
                $this->assertHtmlNotContains('data-vl-comments-gate', $html, $case);
                $this->assertHtmlNotContains('data-vl-comments-consent', $html, $case);
                continue;
            }

            if ($expected === self::LOAD) {
                $this->assertHtmlContains('data-vl-comments-gate', $html, $case);
                $this->assertHtmlContains('<button type="button" data-vl-comments-load', $html, $case);
                $this->assertHtmlContains('<template data-vl-comments-template>', $html, $case);
                $this->assertHtmlNotContains('data-vl-comments-consent', $html, $case);
                continue;
            }

            $this->assertHtmlContains('data-vl-comments-consent', $html, $case);
            $this->assertHtmlContains('<button type="button" data-vl-open-consent', $html, $case);
            // The loader script's selectors mention both markers; only the real
            // elements prove the provider markup is withheld.
            $this->assertHtmlNotContains('<template data-vl-comments-template>', $html, $case);
            $this->assertHtmlNotContains('<button type="button" data-vl-comments-load', $html, $case);

            // Nothing from the provider may leak into the blocked state.
            $this->assertHtmlNotContains('disqus.com/embed.js', $html, $case);
        }
    }

    public function testExternalSystemsRenderOnlyWhenConfigured(): void
    {
        $consent = $this->createConsent(false, null, 'marketing');
        $missing = [
            'disqus'   => ['disqus_shortname' => ''],
            'giscus'   => ['giscus_repo_id' => ''],
            'facebook' => [],
        ];

        foreach (self::$partials as $theme => $path) {
            foreach ($missing as $system => $override) {
                $html = $this->render($path, $override + $this->context($system, false, $consent));
                self::assertStringNotContainsString('<section', $html, $theme . '/' . $system);
            }
        }
    }

    public function testProvidersReceiveACleanUrlAndASupportedLanguage(): void
    {
        $consent = $this->createConsent(false, null, 'marketing');
        $request = ['current_url' => 'https://example.test/post?utm_source=x', 'current_locale' => 'xx'];

        foreach (self::$partials as $theme => $path) {
            $disqus = $this->render($path, $request + $this->context('disqus', false, $consent));
            self::assertStringNotContainsString('utm_source', $disqus, $theme);
            self::assertStringContainsString('this.page.url', $disqus, $theme);

            $giscus = $this->render($path, $request + $this->context('giscus', false, $consent));
            self::assertStringContainsString('data-lang="en"', $giscus, $theme);
        }
    }

    /**
     * @param list<string>|null $accepted
     */
    private function createConsent(bool $bannerOn, ?array $accepted, string $configured): ConsentService
    {
        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => match ($key) {
                'consent_enabled'    => $bannerOn ? '1' : '0',
                'consent_categories' => $configured,
                'consent_version'    => '1',
                default              => $default,
            },
        );

        $consent = new ConsentService(
            $settings,
            $this->createStub(ConsentRepositoryInterface::class),
            require dirname(__DIR__, 3) . '/config/consent.php',
        );

        if ($accepted !== null) {
            $consent->setState(new ConsentState(null, '1', $accepted, true));
        }

        return $consent;
    }

    /**
     * @return array<string, mixed>
     */
    private function context(string $system, bool $bannerOn, ConsentService $consent): array
    {
        // Twig macros only see globals, never the render context — production
        // publishes both of these with addGlobal() as well.
        self::$twig?->addGlobal('__consent', $consent);
        self::$twig?->addGlobal('consent_enabled', $bannerOn);

        return [
            'entity_type'           => 'post',
            'entity_id'             => 1,
            'entity_comment_status' => 'enabled',
            'items'                 => [],
            'comments_total'        => 0,
            'current_path'          => '/post',
            'current_url'           => 'https://example.test/post',
            'current_locale'        => 'en',
            'user'                  => null,
            'comment_system'        => $system,
            'consent_enabled'       => $bannerOn,
            'disqus_shortname'      => 'demo',
            'giscus_repo'           => 'owner/repo',
            'giscus_repo_id'        => 'R_kgDO',
            'giscus_category'       => 'Announcements',
            'giscus_category_id'    => 'DIC_kwDO',
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $path, array $context): string
    {
        $template = self::$twig->createTemplate(
            (string) file_get_contents($path),
            'comments-' . basename(dirname($path)) . '-' . md5($path),
        );

        return $template->render($context);
    }

    private function assertHtmlContains(string $needle, string $haystack, string $case): void
    {
        self::assertStringContainsString($needle, $haystack, $case . ' should contain ' . $needle);
    }

    private function assertHtmlNotContains(string $needle, string $haystack, string $case): void
    {
        self::assertStringNotContainsString($needle, $haystack, $case . ' should not contain ' . $needle);
    }
}
