<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Consent;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Consent\CaptchaUsageInterface;
use ValeApp\Application\Consent\ConsentTextAdvisor;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

final class ConsentTextAdvisorTest extends TestCase
{
    /**
     * @param array<string, string> $settings
     */
    private function advisor(array $settings, bool $captchaInUse = false): ConsentTextAdvisor
    {
        $repository = $this->createStub(SettingsRepositoryInterface::class);
        $repository->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $settings[$key] ?? $default,
        );

        $captchaUsage = $this->createStub(CaptchaUsageInterface::class);
        $captchaUsage->method('usesProviderCaptcha')->willReturn($captchaInUse);

        return new ConsentTextAdvisor($repository, $captchaUsage);
    }

    public function testOnlyNecessaryIsClaimedWhenNothingElseIsActive(): void
    {
        $advisor = $this->advisor([]);

        self::assertFalse($advisor->hasThirdPartyServices());
        self::assertSame(
            ['We use technically necessary cookies to run this site.'],
            $advisor->bannerSentences(),
        );
        self::assertSame(['We use only technically necessary cookies.'], $advisor->noticeSentences());
    }

    public function testProviderUsageAddsItsOwnSentence(): void
    {
        $advisor = $this->advisor([], true);

        self::assertTrue($advisor->mayLoadProviderCaptcha());
        self::assertSame(
            [
                'We use technically necessary cookies to run this site.',
                'Spam protection services on forms load before you choose.',
                'You can change or withdraw your choice at any time.',
            ],
            $advisor->bannerSentences(),
        );
    }

    public function testProviderKeysAreDisclosedWhileTheBannerIsOff(): void
    {
        // The captcha may only appear in content (form builder, newsletter
        // shortcode), where settings cannot see it. The detector still reports
        // usage, so the notice discloses the provider while no banner exists.
        $advisor = $this->advisor([], true);

        self::assertTrue($advisor->mayLoadProviderCaptcha());
        self::assertContains(
            'Spam protection services on forms load before you choose.',
            $advisor->bannerSentences(),
        );
        self::assertContains('Spam protection is active on forms.', $advisor->noticeSentences());
    }

    public function testProviderCaptchaGetsItsOwnCategoryAndBlocksFormsWithoutConsent(): void
    {
        $advisor = $this->advisor(['consent_enabled' => '1'], true);

        self::assertTrue($advisor->requiresCaptcha());
        self::assertSame(['captcha'], $advisor->activeCategories());
        self::assertContains(
            'Spam protection services are loaded only with your consent. Forms that need them stay disabled until you accept spam protection cookies.',
            $advisor->bannerSentences(),
        );
    }

    public function testFallbackSaysMathIsUsedInsteadOfBlockingForms(): void
    {
        $advisor = $this->advisor([
            'consent_enabled'      => '1',
            'consent_gate_captcha' => '1',
        ], true);

        self::assertTrue($advisor->captchaFallbackEnabled());
        self::assertContains(
            'Spam protection services are loaded only with your consent. A simple math question is used otherwise.',
            $advisor->bannerSentences(),
        );
    }

    public function testCaptchaCategoryIsNotOfferedWhileTheBannerIsOff(): void
    {
        $advisor = $this->advisor([], true);

        self::assertFalse($advisor->consentEnabled());
        self::assertFalse($advisor->requiresCaptcha());
        self::assertSame([], $advisor->activeCategories());
    }

    public function testLocalCaptchaTypesAreNotReportedAsThirdParty(): void
    {
        $advisor = $this->advisor([
            'login_captcha_type'    => 'honeypot',
            'register_captcha_type' => 'math',
        ], false);

        self::assertFalse($advisor->hasThirdPartyServices());
    }

    public function testAdvertisingImpliesTheMarketingSentence(): void
    {
        $advisor = $this->advisor([
            'advertisement_enabled' => '1',
            'advertisement_code'    => '<ins class="ads"></ins>',
        ]);

        self::assertSame(['marketing'], $advisor->activeCategories());
        self::assertContains(
            'Marketing and advertising services are loaded only with your consent.',
            $advisor->bannerSentences(),
        );
        self::assertContains('Advertising services are active on this site.', $advisor->noticeSentences());
    }

    public function testCookieSettingCommentsImplyMarketingWithoutNamingTheProvider(): void
    {
        $advisor = $this->advisor(['comment_system' => 'facebook']);

        self::assertTrue($advisor->usesThirdPartyCommentAds());
        self::assertSame(['marketing'], $advisor->activeCategories());
        self::assertContains(
            'Comments need a third-party service, which loads only with your consent.',
            $advisor->bannerSentences(),
        );
        self::assertContains('Third-party comment services are active on this site.', $advisor->noticeSentences());
    }

    public function testGiscusNeedsNoMarketingCategory(): void
    {
        $advisor = $this->advisor(['comment_system' => 'giscus']);

        self::assertFalse($advisor->usesThirdPartyCommentAds());
        self::assertSame([], $advisor->activeCategories());
        self::assertFalse($advisor->hasThirdPartyServices());
    }

    public function testScriptsUseTheirAssignedCategory(): void
    {
        $advisor = $this->advisor([
            'custom_footer_scripts'          => '<script src="https://example.test/a.js"></script>',
            'custom_footer_scripts_category' => 'analytics',
        ]);

        self::assertSame(['analytics'], $advisor->scriptCategories());
        self::assertContains(
            'Analytics services are loaded only with your consent.',
            $advisor->bannerSentences(),
        );
        self::assertNotContains(
            'Marketing and advertising services are loaded only with your consent.',
            $advisor->bannerSentences(),
        );
    }

    public function testUnclassifiedScriptsAreStillDisclosed(): void
    {
        $advisor = $this->advisor([
            'custom_header_scripts' => '<script src="https://example.test/a.js"></script>',
        ]);

        self::assertTrue($advisor->hasUnclassifiedScripts());
        self::assertSame([], $advisor->activeCategories());
        self::assertContains(
            'Additional third-party services are loaded on this site.',
            $advisor->bannerSentences(),
        );
    }

    public function testAnEmptyScriptBlockIsNotReported(): void
    {
        $advisor = $this->advisor([
            'custom_header_scripts'          => '   ',
            'custom_header_scripts_category' => 'marketing',
        ]);

        self::assertSame([], $advisor->scriptCategories());
        self::assertFalse($advisor->hasThirdPartyServices());
    }
}
