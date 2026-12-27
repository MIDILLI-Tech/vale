<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminSystem;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

#[CoversNothing]
final class AdminSystemAuditTest extends TestCase
{
    private const CSRF = 'audit-csrf-token';

    private App $app;
    private DbalConnection $db;
    private static string $dbPath;
    private string $uid;

    public static function setUpBeforeClass(): void
    {
        self::$dbPath = sys_get_temp_dir() . '/vl_audit_admin_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['APP_KEY']   = bin2hex(random_bytes(32));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$dbPath;
        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$dbPath);

        $wrapper = new \Phinx\Wrapper\TextWrapper(new \Phinx\Console\PhinxApplication(), [
            'configuration' => dirname(__DIR__, 3) . '/phinx.php',
            'environment'   => 'default',
        ]);
        $wrapper->getMigrate();
        $wrapper->getSeed();
    }

    public static function tearDownAfterClass(): void
    {
        gc_collect_cycles();
        clearstatcache();
        @unlink(self::$dbPath);
        @unlink(self::$dbPath . '-wal');
        @unlink(self::$dbPath . '-shm');
    }

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [
            'user_id'      => 1,
            'user_role'    => 'super_admin',
            'user'         => [
                'id'       => 1,
                'email'    => 'admin@example.com',
                'role'     => 'super_admin',
                'username' => 'admin',
            ],
            '_csrf_tokens' => self::CSRF,
        ];

        $this->app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->db  = $this->app->getContainer()->get(DbalConnection::class);
        $this->uid = bin2hex(random_bytes(4));
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $path, array $body = [], array $files = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, $path, ['REMOTE_ADDR' => '198.51.100.20'])
            ->withHeader('X-CSRF-Token', self::CSRF)
            ->withParsedBody($body);
        if ($files !== []) {
            $request = $request->withUploadedFiles($files);
        }

        return $this->app->handle($request);
    }

    public function testApiTokenRejectsNonExistentExpiryDate(): void
    {
        $name     = 'Bad expiry ' . $this->uid;
        $response = $this->send('POST', '/admin/api-tokens', [
            'name'       => $name,
            'abilities'  => '*',
            'expires_at' => '2027-02-31',
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'api_tokens WHERE name = ?', [$name]),
            'A non-existent calendar date must not silently become a token expiry.'
        );
        self::assertNotNull($_SESSION['flash_error'] ?? null);
    }

    public function testMailLogsHandleHugePageNumber(): void
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/admin/mail/logs', ['REMOTE_ADDR' => '198.51.100.21'])
            ->withQueryParams(['page' => '9223372036854775807']);

        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testMailSettingsRejectUnknownDriver(): void
    {
        $response = $this->send('PUT', '/admin/mail', [
            'mail_driver'       => 'bogus-driver',
            'mail_from_address' => 'from@example.com',
        ]);

        self::assertSame(302, $response->getStatusCode());
        $stored = $this->db->fetchOne(
            'SELECT value FROM ' . VL_DB_PREFIX . 'settings WHERE group_name = ? AND key = ?',
            ['mail', 'mail_driver']
        );
        self::assertNotSame('bogus-driver', $stored, 'An unknown mail driver must not be saved.');
        self::assertNotNull($_SESSION['flash_error'] ?? null);
    }

    public function testMailTestRejectsInvalidRecipientAddress(): void
    {
        /** @var DbalSettingsRepository $settings */
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('mail_driver', 'log', 'mail');

        $response = $this->send('POST', '/admin/mail/test', ['test_to' => 'not-an-email']);

        self::assertSame(302, $response->getStatusCode());
        self::assertNull($_SESSION['flash_success'] ?? null, 'No test mail may be sent to an invalid address.');
        self::assertNotNull($_SESSION['flash_error'] ?? null);
    }

    public function testCsvImportHandlesQuotedCommaInSemicolonDelimitedFile(): void
    {
        $email = 'csv-' . $this->uid . '@example.com';
        $csv   = "Email;Name;Status;\"Extra, Column\"\n"
            . $email . ";\"Doe, John\";active;x\n";

        $upload = new UploadedFile(
            (new StreamFactory())->createStream($csv),
            'subscribers.csv',
            'text/csv',
            strlen($csv),
            UPLOAD_ERR_OK
        );

        $response = $this->send(
            'POST',
            '/admin/newsletter/subscribers/import',
            ['default_status' => 'active'],
            ['csv_file' => $upload]
        );

        self::assertSame(302, $response->getStatusCode());
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'newsletter_subscribers WHERE email = ?',
            [$email]
        );
        self::assertIsArray($row, 'The semicolon-delimited subscriber must be imported.');
        self::assertSame('Doe, John', $row['name']);
        self::assertSame('active', $row['status']);
    }

    public function testExportSelectedWithoutIdsDoesNotExportAllSubscribers(): void
    {
        $email = 'export-' . $this->uid . '@example.com';
        /** @var SubscriberRepositoryInterface $subscribers */
        $subscribers = $this->app->getContainer()->get(SubscriberRepositoryInterface::class);
        $subscriber  = new Subscriber($email, bin2hex(random_bytes(16)));
        $subscriber->confirm();
        $subscribers->save($subscriber);

        $response = $this->send('POST', '/admin/newsletter/subscribers/export', [
            'export_scope' => 'selected',
        ]);

        self::assertSame(200, $response->getStatusCode());
        $csv = (string) $response->getBody();
        self::assertStringContainsString('Email,Name,Status', $csv);
        self::assertStringNotContainsString($email, $csv, 'An empty selection must not fall back to exporting every subscriber.');
    }

    public function testCampaignInvalidScheduledDateKeepsDraft(): void
    {
        $subject  = 'Audit Campaign ' . $this->uid;
        $response = $this->send('POST', '/admin/newsletter/campaigns', [
            'subject'      => $subject,
            'body_html'    => '<p>Hello</p>',
            'scheduled_at' => '2027-02-31T10:00',
        ]);

        self::assertSame(302, $response->getStatusCode());
        $row = $this->db->fetchAssociative(
            'SELECT status, scheduled_at FROM ' . VL_DB_PREFIX . 'newsletter_campaigns WHERE subject = ?',
            [$subject]
        );
        self::assertIsArray($row);
        self::assertSame('draft', $row['status'], 'An invalid calendar date must not schedule the campaign.');
        self::assertNull($row['scheduled_at']);
    }

    public function testCampaignRejectsInvalidFromEmail(): void
    {
        $subject  = 'Bad From ' . $this->uid;
        $response = $this->send('POST', '/admin/newsletter/campaigns', [
            'subject'    => $subject,
            'body_html'  => '<p>Hello</p>',
            'from_email' => 'not-an-email',
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'newsletter_campaigns WHERE subject = ?', [$subject])
        );
        self::assertNotNull($_SESSION['flash_error'] ?? null);
    }

    public function testCampaignClampsVariationBWeight(): void
    {
        $subject  = 'Weight Campaign ' . $this->uid;
        $response = $this->send('POST', '/admin/newsletter/campaigns', [
            'subject'            => $subject,
            'body_html'          => '<p>Hello</p>',
            'ab_test_enabled'    => '1',
            'variation_b_weight' => '150',
        ]);

        self::assertSame(302, $response->getStatusCode());
        $weight = $this->db->fetchOne(
            'SELECT variation_b_weight FROM ' . VL_DB_PREFIX . 'newsletter_campaigns WHERE subject = ?',
            [$subject]
        );
        self::assertSame(100, (int) $weight, 'A/B weight is a percentage and must be clamped to 0-100.');
    }

    public function testAutomationNegativeDelayIsClampedToZero(): void
    {
        $name     = 'Neg Delay ' . $this->uid;
        $response = $this->send('POST', '/admin/newsletter/automations', [
            'name'         => $name,
            'trigger_type' => 'manual',
            'steps'        => [[
                'delay'      => '-5',
                'delay_unit' => 'minutes',
                'subject'    => 'Hello',
                'body_html'  => '<p>Hi</p>',
            ]],
        ]);

        self::assertSame(302, $response->getStatusCode());
        $delay = $this->automationStepValue($name, 'delay_minutes');
        self::assertSame(0, (int) $delay, 'A negative step delay must not schedule the mail in the past.');
    }

    public function testAutomationHugeDelayDoesNotOverflow(): void
    {
        $name     = 'Huge Delay ' . $this->uid;
        $response = $this->send('POST', '/admin/newsletter/automations', [
            'name'         => $name,
            'trigger_type' => 'manual',
            'steps'        => [[
                'delay'      => '9223372036854775807',
                'delay_unit' => 'weeks',
                'subject'    => 'Hello',
                'body_html'  => '<p>Hi</p>',
            ]],
        ]);

        self::assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $delay = $this->automationStepValue($name, 'delay_minutes');
        self::assertNotNull($delay);
        self::assertGreaterThan(0, (int) $delay);
    }

    public function testAutomationClampsVariationBWeight(): void
    {
        $name     = 'Weight Auto ' . $this->uid;
        $response = $this->send('POST', '/admin/newsletter/automations', [
            'name'         => $name,
            'trigger_type' => 'manual',
            'steps'        => [[
                'delay'              => '1',
                'delay_unit'         => 'days',
                'subject'            => 'Hello',
                'body_html'          => '<p>Hi</p>',
                'ab_test_enabled'    => '1',
                'variation_b_weight' => '150',
            ]],
        ]);

        self::assertSame(302, $response->getStatusCode());
        $weight = $this->automationStepValue($name, 'variation_b_weight');
        self::assertSame(100, (int) $weight, 'A/B weight is a percentage and must be clamped to 0-100.');
    }

    private function automationStepValue(string $sequenceName, string $column): mixed
    {
        return $this->db->fetchOne(
            'SELECT st.' . $column . ' FROM ' . VL_DB_PREFIX . 'automation_steps st'
            . ' INNER JOIN ' . VL_DB_PREFIX . 'automation_sequences s ON s.id = st.sequence_id'
            . ' WHERE s.name = ?',
            [$sequenceName]
        );
    }
}
