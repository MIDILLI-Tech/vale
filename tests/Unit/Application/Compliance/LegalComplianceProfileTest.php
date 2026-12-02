<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Compliance;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Compliance\LegalComplianceProfile;

final class LegalComplianceProfileTest extends TestCase
{
    public function testVerifiedReviewsItemReportsStatusAndSettingsLink(): void
    {
        $catalog = [
            'items' => [
                'verified_reviews' => [
                    'setting'          => 'only_verified_buyers_can_review',
                    'fallback_setting' => 'show_verified_badge',
                    'link'             => '/admin/settings?tab=ecommerce&subtab=product',
                    'link_text'        => 'Review settings',
                ],
            ],
            'regions' => [
                'de' => [
                    'label'         => 'Germany',
                    'consent_model' => 'opt-in',
                    'levels'        => ['verified_reviews' => 'required'],
                ],
            ],
            'countries'       => ['DE' => 'de'],
            'default_region'  => 'de',
        ];

        $profile = new LegalComplianceProfile($catalog);

        $off = $profile->checklist('DE', ['only_verified_buyers_can_review' => '0'])[0];
        self::assertSame('missing', $off['status']);
        self::assertSame('/admin/settings?tab=ecommerce&subtab=product', $off['link']);

        // A visible badge does not stop unverified buyers from reviewing.
        $badgeOnly = $profile->checklist('DE', ['show_verified_badge' => '1'])[0];
        self::assertSame(LegalComplianceProfile::STATUS_PARTIAL, $badgeOnly['status']);

        $acknowledged = $profile->checklist('DE', [
            'only_verified_buyers_can_review' => '0',
            'legal_acknowledgements'          => json_encode(['verified_reviews' => '2026-11-27']),
        ])[0];
        self::assertSame(LegalComplianceProfile::STATUS_ACKNOWLEDGED, $acknowledged['status']);

        $on = $profile->checklist('DE', ['only_verified_buyers_can_review' => '1'])[0];
        self::assertSame(LegalComplianceProfile::STATUS_CONFIGURED, $on['status']);
    }

    public function testIpPrivacyUsesTheAllowedModesAndTheShippedDefault(): void
    {
        $catalog = [
            'items' => [
                'ip_privacy' => [
                    'setting' => 'ip_privacy_mode',
                    'in'      => ['remove', 'mask'],
                    'default' => 'mask',
                    'link'    => '/admin/settings?tab=legal&subtab=ip-privacy',
                ],
            ],
            'regions' => [
                'eu' => [
                    'label'         => 'European Union',
                    'consent_model' => 'opt-in',
                    'levels'        => ['ip_privacy' => 'recommended'],
                ],
            ],
            'countries'      => ['DE' => 'eu'],
            'default_region' => 'eu',
        ];

        $profile = new LegalComplianceProfile($catalog);

        // Nothing stored on a fresh install: the effective mode is mask.
        self::assertSame(LegalComplianceProfile::STATUS_CONFIGURED, $profile->checklist('DE', [])[0]['status']);
        self::assertSame(LegalComplianceProfile::STATUS_CONFIGURED, $profile->checklist('DE', ['ip_privacy_mode' => 'mask'])[0]['status']);
        self::assertSame(LegalComplianceProfile::STATUS_CONFIGURED, $profile->checklist('DE', ['ip_privacy_mode' => 'remove'])[0]['status']);
        self::assertSame(LegalComplianceProfile::STATUS_MISSING, $profile->checklist('DE', ['ip_privacy_mode' => 'full'])[0]['status']);
        self::assertSame('/admin/settings?tab=legal&subtab=ip-privacy', $profile->checklist('DE', [])[0]['link']);
    }

    public function testFullIpAddressesRaiseAFindingInEuRegions(): void
    {
        $catalog = $this->catalog();
        $catalog['items']['ip_privacy'] = [
            'setting' => 'ip_privacy_mode',
            'in'      => ['remove', 'mask'],
            'default' => 'mask',
        ];
        $catalog['regions']['de']['levels']['ip_privacy'] = 'recommended';
        $catalog['audits']['ip_addresses_full'] = [
            'regions'   => ['de'],
            'severity'  => 'warning',
            'when'      => [['setting' => 'ip_privacy_mode', 'is' => 'full']],
            'link'      => '/admin/settings?tab=legal&subtab=ip-privacy',
            'link_text' => 'IP privacy settings',
        ];

        $profile = new LegalComplianceProfile($catalog);

        $full = array_column($profile->findings('DE', ['ip_privacy_mode' => 'full']), 'id');
        self::assertContains('ip_addresses_full', $full);

        $masked = array_column($profile->findings('DE', ['ip_privacy_mode' => 'mask']), 'id');
        self::assertNotContains('ip_addresses_full', $masked);
    }

    private function catalog(): array
    {
        return [
            'items' => [
                'imprint'    => ['setting' => 'policy_page_imprint'],
                'privacy'    => ['setting' => 'policy_page_privacy'],
                'withdrawal' => ['available' => false],
                'consent'    => ['setting' => 'consent_enabled', 'fallback_setting' => 'cookie_warning_enabled'],
                'us_optout'  => ['setting' => 'consent_us_optout_enabled'],
            ],
            'regions' => [
                'de' => [
                    'label'         => 'Germany',
                    'consent_model' => 'opt-in',
                    'levels'        => [
                        'imprint'    => 'required',
                        'privacy'    => 'required',
                        'withdrawal' => 'required',
                        'consent'    => 'required',
                    ],
                ],
                'us' => [
                    'label'         => 'United States',
                    'consent_model' => 'opt-out',
                    'levels'        => [
                        'privacy'   => 'recommended',
                        'us_optout' => 'required',
                    ],
                ],
                'other' => [
                    'label'         => 'Other',
                    'consent_model' => 'opt-in',
                    'levels'        => ['privacy' => 'recommended'],
                ],
            ],
            'countries'      => ['DE' => 'de', 'US' => 'us'],
            'default_region' => 'other',
            'audits'         => [
                'banner_off'  => [
                    'regions'   => ['de'],
                    'severity'  => 'warning',
                    'when'      => [['setting' => 'consent_enabled', 'not' => '1']],
                    'link'      => '/admin/settings?tab=legal&subtab=consent',
                    'link_text' => 'Cookie Consent',
                ],
                'ads_ungated' => [
                    'regions'   => ['de'],
                    'severity'  => 'warning',
                    'when'      => [
                        ['setting' => 'ads', 'is' => '1'],
                        ['setting' => 'ads_gated', 'not' => '1'],
                    ],
                    'link'      => '/admin/settings?tab=content&subtab=ads',
                    'link_text' => 'Advertisement',
                ],
                'captcha'     => [
                    'regions'   => ['de'],
                    'severity'  => 'warning',
                    'when'      => [
                        ['any' => [
                            ['setting' => 'captcha_a', 'in' => ['recaptcha']],
                            ['setting' => 'captcha_b', 'in' => ['hcaptcha']],
                        ]],
                        ['setting' => 'captcha_gate', 'not' => '1'],
                    ],
                    'link'      => '/admin/settings?tab=legal&subtab=consent',
                    'link_text' => 'Cookie Consent',
                ],
                'us_only'     => [
                    'regions'   => ['us'],
                    'severity'  => 'info',
                    'when'      => [['setting' => 'consent_enabled', 'is' => '1']],
                    'link'      => '/admin/settings?tab=legal&subtab=consent',
                    'link_text' => 'Cookie Consent',
                ],
            ],
        ];
    }

    private function profile(): LegalComplianceProfile
    {
        return new LegalComplianceProfile($this->catalog());
    }

    public function testRegionIsResolvedFromTheCountryMap(): void
    {
        $profile = $this->profile();

        self::assertSame('de', $profile->regionFor('de'));
        self::assertSame('us', $profile->regionFor(' US '));
        self::assertSame('other', $profile->regionFor('XX'));
        self::assertSame('other', $profile->regionFor(''));
        self::assertSame('Germany', $profile->summary('DE')['label']);
        self::assertSame('opt-out', $profile->summary('US')['consent_model']);
    }

    public function testCountryRegionsCoversEveryCode(): void
    {
        self::assertSame(
            ['DE' => 'de', 'FR' => 'other', 'US' => 'us'],
            $this->profile()->countryRegions(['DE', 'FR', 'US']),
        );
    }

    public function testChecklistReportsConfiguredMissingPartialAndUnavailable(): void
    {
        $checklist = $this->profile()->checklist('DE', [
            'policy_page_privacy'    => 'privacy',
            'consent_enabled'        => '0',
            'cookie_warning_enabled' => '1',
        ]);

        $statuses = [];
        foreach ($checklist as $item) {
            $statuses[$item['key']] = $item['status'];
        }

        self::assertSame(LegalComplianceProfile::STATUS_CONFIGURED, $statuses['privacy']);
        self::assertSame(LegalComplianceProfile::STATUS_MISSING, $statuses['imprint']);
        self::assertSame(LegalComplianceProfile::STATUS_UNAVAILABLE, $statuses['withdrawal']);
        self::assertSame(LegalComplianceProfile::STATUS_PARTIAL, $statuses['consent']);
    }

    public function testAcknowledgementSilencesAnItemWithoutClaimingItIsConfigured(): void
    {
        $settings = [
            'legal_acknowledgements' => json_encode(['imprint' => '2026-11-26', 'withdrawal' => '2026-11-26']),
        ];

        $checklist = $this->profile()->checklist('DE', $settings);
        $rows      = [];
        foreach ($checklist as $item) {
            $rows[$item['key']] = $item;
        }

        self::assertSame(LegalComplianceProfile::STATUS_ACKNOWLEDGED, $rows['imprint']['status']);
        self::assertTrue($rows['imprint']['acknowledged']);
        self::assertSame(LegalComplianceProfile::STATUS_ACKNOWLEDGED, $rows['withdrawal']['status']);

        $ids = array_column($this->profile()->findings('DE', $settings), 'id');
        self::assertContains('missing_documents', $ids);
        self::assertNotContains('imprint', $ids);
    }

    public function testMissingRequiredDocumentsAreReportedOnce(): void
    {
        $findings = $this->profile()->findings('DE', ['consent_enabled' => '1']);
        $missing  = array_values(array_filter(
            $findings,
            static fn (array $finding): bool => $finding['id'] === 'missing_documents',
        ));

        self::assertCount(1, $missing);
        self::assertSame('warning', $missing[0]['severity']);
        self::assertSame('/admin/settings?tab=legal', $missing[0]['link']);
    }

    public function testAuditsAreLimitedToTheirRegions(): void
    {
        $ids = array_column($this->profile()->findings('US', ['consent_enabled' => '1']), 'id');

        self::assertContains('us_only', $ids);
        self::assertNotContains('banner_off', $ids);
    }

    public function testAuditConditionsSupportAnyAndRequireAll(): void
    {
        $profile = $this->profile();

        $hit = array_column($profile->findings('DE', [
            'consent_enabled' => '1',
            'captcha_b'       => 'hcaptcha',
            'captcha_gate'    => '0',
        ]), 'id');
        self::assertContains('captcha', $hit);

        $gated = array_column($profile->findings('DE', [
            'consent_enabled' => '1',
            'captcha_b'       => 'hcaptcha',
            'captcha_gate'    => '1',
        ]), 'id');
        self::assertNotContains('captcha', $gated);

        $covered = array_column($profile->findings('DE', [
            'consent_enabled' => '1',
            'ads'             => '1',
            'ads_gated'       => '1',
        ]), 'id');
        self::assertNotContains('ads_ungated', $covered);
    }

    public function testBannerOffFindingCarriesItsSettingsLink(): void
    {
        $findings = $this->profile()->findings('DE', ['consent_enabled' => '0']);
        $banner   = array_values(array_filter(
            $findings,
            static fn (array $finding): bool => $finding['id'] === 'banner_off',
        ));

        self::assertCount(1, $banner);
        self::assertSame('/admin/settings?tab=legal&subtab=consent', $banner[0]['link']);
        self::assertSame('warning', $banner[0]['severity']);
    }

    public function testFilterCatalogDropsShopItemsWhenShopIsOff(): void
    {
        $catalog = [
            'items' => [
                'imprint'    => ['setting' => 'policy_page_imprint'],
                'withdrawal' => ['setting' => 'compliance_withdrawal_function', 'feature' => 'shop'],
            ],
            'regions' => [
                'eu' => ['levels' => ['imprint' => 'required', 'withdrawal' => 'required']],
            ],
        ];

        $filtered = LegalComplianceProfile::filterCatalog($catalog, false);

        self::assertArrayHasKey('imprint', $filtered['items']);
        self::assertArrayNotHasKey('withdrawal', $filtered['items']);
        self::assertArrayHasKey('imprint', $filtered['regions']['eu']['levels']);
        self::assertArrayNotHasKey('withdrawal', $filtered['regions']['eu']['levels']);
        self::assertSame($catalog, LegalComplianceProfile::filterCatalog($catalog, true));
    }
}
