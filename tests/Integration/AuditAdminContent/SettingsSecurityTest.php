<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminContent;

use PHPUnit\Framework\Attributes\CoversNothing;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

#[CoversNothing]
final class SettingsSecurityTest extends AdminContentTestCase
{
    public function testConsentSubtabSaveKeepsLegalProfileAndAcknowledgements(): void
    {
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('legal_profile_country', 'DE', 'legal');
        $settings->set('legal_acknowledgements', json_encode(['imprint' => '2026-01-01']), 'legal');

        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $response = $this->send('PUT', '/admin/settings', [
            '_group'          => 'legal',
            '_subtab'         => 'consent',
            'consent_enabled' => '0',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('DE', $settings->get('legal_profile_country', ''));
        $acks = json_decode((string) $settings->get('legal_acknowledgements', ''), true);
        self::assertIsArray($acks);
        self::assertSame('2026-01-01', $acks['imprint'] ?? null);
    }

    public function testSettingsViewOnlyUserCannotSeeStoredSecrets(): void
    {
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $secrets  = [
            'mail_smtp_pass'        => 'SMTP-SECRET-987',
            'mail_resend_api_key'   => 'RESEND-SECRET-123',
            'fx_api_key'            => 'FX-SECRET-456',
            'collaboration_secret'  => 'COLLAB-SECRET-789',
            'cron_secret'           => 'CRON-SECRET-321',
            'steam_api_key'         => 'STEAM-SECRET-654',
        ];
        foreach ($secrets as $key => $value) {
            $settings->set($key, $value, 'mail');
        }

        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['settings.view']);

        $response = $this->send('GET', '/admin/settings');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        foreach ($secrets as $key => $value) {
            self::assertStringNotContainsString($value, $html, 'Secret setting leaked: ' . $key);
        }
    }

    public function testExportDataDoesNotMatchOtherEmailsByLikeWildcard(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $this->db->insert(VL_DB_PREFIX . 'orders', [
            'order_number' => 'ORD-MATCH-1',
            'status'       => 'completed',
            'currency'     => 'EUR',
            'total'        => 10,
            'billing'      => json_encode(['email' => 'a_b@example.com', 'first_name' => 'Exact']),
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);
        $this->db->insert(VL_DB_PREFIX . 'orders', [
            'order_number' => 'ORD-OTHER-2',
            'status'       => 'completed',
            'currency'     => 'EUR',
            'total'        => 20,
            'billing'      => json_encode(['email' => 'axb@example.com', 'first_name' => 'Other']),
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        $response = $this->send('POST', '/admin/settings/export-data', [
            'email' => 'a_b@example.com',
        ], $this->csrfHeaders());

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        self::assertIsArray($payload);
        $numbers = array_column($payload['orders'] ?? [], 'order_number');
        self::assertSame(['ORD-MATCH-1'], $numbers);
    }
}
