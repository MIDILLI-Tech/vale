<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditShopFront;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use ValeApp\Application\Mail\MailService;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Mail\ValueObject\MailMessage;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

#[CoversNothing]
final class AccountAuditTest extends TestCase
{
    private App $app;
    private Connection $db;
    private RecordingMailer $mailer;
    private static string $testDbPath;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_audit_account_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['APP_KEY']   = bin2hex(random_bytes(32));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$testDbPath;

        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$testDbPath);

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
        @unlink(self::$testDbPath);
        @unlink(self::$testDbPath . '-wal');
        @unlink(self::$testDbPath . '-shm');
    }

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];

        $app          = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app    = $app;
        $this->db     = $app->getContainer()->get(Connection::class);
        $this->mailer = new RecordingMailer();

        $container = $app->getContainer();
        $container->set(MailService::class, new MailService(
            $this->mailer,
            $container->get(\Slim\Views\Twig::class),
            $container->get(\ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface::class),
            $container->get(Translator::class),
            $container->get(ThemeManager::class),
        ));
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** @param array<string, mixed> $extra */
    private function createUser(string $email, string $role = 'subscriber', array $extra = []): int
    {
        $this->db->insert(VL_DB_PREFIX . 'users', $extra + [
            'email'             => $email,
            'password'          => password_hash('Curr3nt!pass', PASSWORD_BCRYPT, ['cost' => 4]),
            'name'              => 'Test User',
            'email_verified_at' => '2026-01-01 00:00:00',
        ]);
        $id     = (int) $this->db->lastInsertId();
        $roleId = $this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'roles WHERE slug = ?', [$role]);
        self::assertNotFalse($roleId);
        $this->db->insert(VL_DB_PREFIX . 'user_roles', ['user_id' => $id, 'role_id' => (int) $roleId]);

        return $id;
    }

    private function login(int $userId, string $role = 'subscriber'): void
    {
        $_SESSION = [
            'user_id'          => $userId,
            'user_role'        => $role,
            'user_permissions' => [],
            '_csrf_tokens'     => 'audit-token',
        ];
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $path, array $body = [], string $referer = ''): ResponseInterface
    {
        $request = (new RequestFactory())->createRequest($method, $path)
            ->withHeader('X-CSRF-Token', 'audit-token')
            ->withParsedBody($body);
        if ($referer !== '') {
            $request = $request->withHeader('Referer', $referer);
        }
        return $this->app->handle($request);
    }

    private function setSetting(string $key, string $value): void
    {
        $this->app->getContainer()->get(\ValeApp\Infrastructure\Persistence\DbalSettingsRepository::class)->set($key, $value);
    }

    private function createLifetimeSubscription(int $userId, string $planName): string
    {
        $slug = 'plan-' . bin2hex(random_bytes(4));
        $this->db->insert(VL_DB_PREFIX . 'membership_plans', [
            'name'          => $planName,
            'slug'          => $slug,
            'price'         => 99.00,
            'plan_interval' => 'one_time',
            'gateway'       => 'paypal',
            'tag'           => 'tag-' . $slug,
        ]);
        $planId    = (int) $this->db->lastInsertId();
        $gatewayId = 'LIFETIME-' . strtoupper(bin2hex(random_bytes(4)));
        $this->db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $planId,
            'status'                  => 'active',
            'gateway'                 => 'paypal',
            'gateway_subscription_id' => $gatewayId,
        ]);

        return $gatewayId;
    }

    private function enableTwoFactorFor(int $userId, string $recoveryCode = 'RECOVERY-CODE-1'): void
    {
        $users = $this->app->getContainer()->get(UserRepositoryInterface::class);
        $user  = $users->findById($userId);
        self::assertNotNull($user);
        $user->setTwoFactorSecret('JBSWY3DPEHPK3PXP');
        $user->setTwoFactorEnabled(true);
        $user->setTwoFactorRecoveryCodes([$recoveryCode]);
        $users->save($user);
    }

    public function testDisableTwoFactorRequiresCurrentPassword(): void
    {
        $id = $this->createUser('disable-2fa-nopass@example.com');
        $this->enableTwoFactorFor($id);
        $this->login($id);

        $response = $this->send('POST', '/account/two-factor/disable', [
            'recovery_code' => 'RECOVERY-CODE-1',
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            1,
            (int) $this->db->fetchOne('SELECT two_factor_enabled FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$id]),
            'Disabling 2FA without the current password must not change the account.',
        );
        $users = $this->app->getContainer()->get(UserRepositoryInterface::class);
        self::assertSame(['RECOVERY-CODE-1'], $users->findById($id)?->getTwoFactorRecoveryCodes());
    }

    public function testDisableTwoFactorRejectsWrongPassword(): void
    {
        $id = $this->createUser('disable-2fa-wrongpass@example.com');
        $this->enableTwoFactorFor($id);
        $this->login($id);

        $response = $this->send('POST', '/account/two-factor/disable', [
            'current_password' => 'NotThePassword!1',
            'recovery_code'    => 'RECOVERY-CODE-1',
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            1,
            (int) $this->db->fetchOne('SELECT two_factor_enabled FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$id]),
            'A wrong current password must not disable 2FA.',
        );
    }

    public function testDisableTwoFactorWithPasswordAndRecoveryCode(): void
    {
        $id = $this->createUser('disable-2fa-ok@example.com');
        $this->enableTwoFactorFor($id);
        $this->login($id);

        $response = $this->send('POST', '/account/two-factor/disable', [
            'current_password' => 'Curr3nt!pass',
            'recovery_code'    => 'RECOVERY-CODE-1',
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT two_factor_enabled FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$id]),
        );
    }

    public function testProfileCanBeSavedWhenEmailChangeIsDisabled(): void
    {
        $id = $this->createUser('email-disabled@example.com');
        $this->setSetting('enable_email_change', '0');
        $this->login($id);

        $response = $this->send('POST', '/account/profile', [
            'name'     => 'Renamed User',
            'locale'   => 'en',
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('Renamed User', $this->db->fetchOne('SELECT name FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$id]));
    }

    public function testFailedProfileValidationDoesNotPersistPublicProfileFields(): void
    {
        $id = $this->createUser('partial-save@example.com', 'subscriber', ['bio' => null]);
        $this->login($id);

        $response = $this->send('POST', '/account/profile', [
            'name'   => '',
            'email'  => 'partial-save@example.com',
            'bio'    => 'Saved despite the validation error',
        ]);

        self::assertSame(422, $response->getStatusCode());
        self::assertNull($this->db->fetchOne('SELECT bio FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$id]));
    }

    public function testVerificationEmailUsesConfiguredVerifyPrefix(): void
    {
        $id = $this->createUser('verify-prefix@example.com', 'subscriber', ['email_verified_at' => null]);
        $this->setSetting('routing_verify_email_prefix', '/confirm-email');
        $this->login($id);

        $response = $this->send('POST', '/account/verify-email/resend');

        self::assertSame(302, $response->getStatusCode());
        $customerMail = $this->customerMessage('verify-prefix@example.com');
        self::assertStringContainsString('/confirm-email?', $customerMail->htmlBody);
        self::assertStringNotContainsString('/verify-email?', $customerMail->htmlBody);
    }

    public function testSubscriptionCancellationMailUsesConfiguredMembershipPrefix(): void
    {
        $id = $this->createUser('membership-link@example.com');
        $this->createLifetimeSubscription($id, 'Gold Plan');
        $this->setSetting('routing_membership_prefix', '/plans');
        $this->login($id);

        $response = $this->send('POST', '/account/subscription/cancel');

        self::assertSame(302, $response->getStatusCode());
        $customerMail = $this->customerMessage('membership-link@example.com');
        self::assertStringContainsString('/plans', $customerMail->htmlBody);
        self::assertStringNotContainsString('/membership', $customerMail->htmlBody);
    }

    public function testLifetimeSubscriptionCancellationEndsAccessImmediately(): void
    {
        $id        = $this->createUser('lifetime-cancel@example.com');
        $gatewayId = $this->createLifetimeSubscription($id, 'Lifetime Plan');
        $this->login($id);

        $response = $this->send('POST', '/account/subscription/cancel');
        $row      = $this->db->fetchAssociative(
            'SELECT status, cancel_at_period_end FROM ' . VL_DB_PREFIX . 'user_subscriptions WHERE gateway_subscription_id = ?',
            [$gatewayId],
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertIsArray($row);
        self::assertSame('cancelled', $row['status']);
        self::assertSame(0, (int) $row['cancel_at_period_end']);
    }

    public function testSubscriptionCancellationMailNamesThePlan(): void
    {
        $id = $this->createUser('plan-name@example.com');
        $this->createLifetimeSubscription($id, 'Gold Plan');
        $this->login($id);

        $this->send('POST', '/account/subscription/cancel');

        $customerMail = $this->customerMessage('plan-name@example.com');
        self::assertStringContainsString('Gold Plan', $customerMail->htmlBody);
    }

    public function testOrdersPageEscapesScriptTagsInEmbeddedJson(): void
    {
        $id = $this->createUser('orders-xss@example.com');
        $this->db->insert(VL_DB_PREFIX . 'orders', [
            'order_number'     => 'ORD-AUDIT-XSS',
            'user_id'          => $id,
            'status'           => 'completed',
            'currency'         => 'USD',
            'subtotal'         => 10.00,
            'total'            => 10.00,
            'billing'          => '{}',
            'shipping_address' => '{}',
        ]);
        $orderId = (int) $this->db->lastInsertId();
        $this->db->insert(VL_DB_PREFIX . 'order_items', [
            'order_id' => $orderId,
            'name'     => 'Bad </script><script>alert(1)</script>',
            'quantity' => 1,
            'price'    => 10.00,
            'subtotal' => 10.00,
            'total'    => 10.00,
        ]);
        $this->login($id);

        $body = (string) $this->send('GET', '/account/orders')->getBody();

        self::assertStringNotContainsString('</script><script>alert(1)', $body);
        self::assertStringContainsString('\u003C', $body);
    }

    private function customerMessage(string $email): MailMessage
    {
        foreach ($this->mailer->messages as $message) {
            if ($message->to === $email) {
                return $message;
            }
        }
        self::fail('No mail sent to ' . $email . '. Messages: ' . implode(', ', array_map(
            static fn (MailMessage $m): string => $m->to,
            $this->mailer->messages,
        )));
    }
}

final class RecordingMailer implements MailInterface
{
    /** @var list<MailMessage> */
    public array $messages = [];

    public function send(MailMessage $message): void
    {
        $this->messages[] = $message;
    }

    public function sendBatch(array $messages): void
    {
        foreach ($messages as $message) {
            $this->send($message);
        }
    }

    public function getMaxBatchSize(): int
    {
        return 50;
    }

    public function driverName(): string
    {
        return 'log';
    }
}
