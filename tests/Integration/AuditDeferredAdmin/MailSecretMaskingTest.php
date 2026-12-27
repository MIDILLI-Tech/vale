<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditDeferredAdmin;

use PHPUnit\Framework\Attributes\CoversNothing;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Tests\Integration\AuditAdminContent\AdminContentTestCase;

#[CoversNothing]
final class MailSecretMaskingTest extends AdminContentTestCase
{
    public function testEditFormNeverExposesMailSecretsAndPlaceholderPreservesThem(): void
    {
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $secrets  = [
            'mail_smtp_pass'         => 'SMTP-SECRET-987',
            'mail_resend_api_key'    => 'RESEND-SECRET-123',
            'mail_unosend_api_key'   => 'UNOSEND-SECRET-321',
            'mail_mailgun_api_key'   => 'MAILGUN-SECRET-456',
            'mail_sendgrid_api_key'  => 'SENDGRID-SECRET-654',
        ];
        foreach ($secrets as $key => $value) {
            $settings->set($key, $value, 'mail');
        }

        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $page = $this->send('GET', '/admin/settings');
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        foreach ($secrets as $key => $value) {
            self::assertStringNotContainsString($value, $html, 'Mail secret leaked to the edit form: ' . $key);
        }

        $response = $this->send('PUT', '/admin/mail', [
            'mail_driver'            => 'smtp',
            'mail_from_address'      => 'noreply@example.com',
            'mail_from_name'         => 'Vale',
            'mail_smtp_host'         => 'smtp.example.com',
            'mail_smtp_port'         => '587',
            'mail_smtp_user'         => 'smtp-user',
            'mail_smtp_pass'         => '••••••••',
            'mail_smtp_encryption'   => 'tls',
            'mail_resend_api_key'    => '••••••••',
            'mail_unosend_api_key'   => '••••••••',
            'mail_mailgun_api_key'   => '••••••••',
            'mail_mailgun_domain'    => 'mg.example.com',
            'mail_sendgrid_api_key'  => '••••••••',
            'mail_log_enabled'       => '1',
            'mail_batch_enabled'     => '1',
            'mail_batch_size'        => '1000',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        foreach ($secrets as $key => $value) {
            self::assertSame($value, $settings->get($key, ''), 'Masked placeholder overwrote mail secret: ' . $key);
        }
    }
}
