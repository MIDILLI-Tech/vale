<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Admin;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\RequestFactory;
use ValeApp\Domain\Newsletter\Entity\AutomationSequence;
use ValeApp\Domain\Newsletter\Entity\AutomationStep;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\AutomationRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;

#[CoversNothing]
final class NewsletterManualEnrollmentTest extends TestCase
{
    private App $app;
    private static string $testDbPath;
    private static ?DbalConnection $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_manual_enroll_test_' . bin2hex(random_bytes(8)) . '.sqlite';

        $_ENV['APP_KEY']   = bin2hex(random_bytes(32));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$testDbPath;

        putenv('APP_KEY=' . $_ENV['APP_KEY']);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$testDbPath);

        $phinxApp = new \Phinx\Console\PhinxApplication();
        $wrapper  = new \Phinx\Wrapper\TextWrapper($phinxApp, [
            'configuration' => dirname(__DIR__, 3) . '/phinx.php',
            'environment'   => 'default',
        ]);
        $wrapper->getMigrate();
        $wrapper->getSeed();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            try {
                self::$db->close();
            } catch (\Throwable) {
            }
            self::$db = null;
        }

        gc_collect_cycles();
        clearstatcache();

        @unlink(self::$testDbPath);
        @unlink(self::$testDbPath . '-wal');
        @unlink(self::$testDbPath . '-shm');
    }

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $_SESSION['user_id']      = 1;
        $_SESSION['user_role']    = 'super_admin';
        $_SESSION['user']         = [
            'id'       => 1,
            'email'    => 'admin@example.com',
            'role'     => 'super_admin',
            'username' => 'admin',
        ];
        $_SESSION['_csrf_tokens'] = 'test-token';

        /** @var App $app */
        $app       = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $app;

        if (self::$db === null) {
            self::$db = $app->getContainer()->get(DbalConnection::class);
        }
    }

    private function manualSequence(): int
    {
        $automations = $this->app->getContainer()->get(AutomationRepositoryInterface::class);
        $sequence    = $automations->saveSequence(new AutomationSequence('Hand-picked ' . bin2hex(random_bytes(4)), 'manual'));
        $automations->saveStep(new AutomationStep((int) $sequence->getId(), 0, 0, 'Hello', '<p>Hi</p>'));

        return (int) $sequence->getId();
    }

    private function subscriber(string $status): int
    {
        $subscriber = new Subscriber(bin2hex(random_bytes(6)) . '@example.com', bin2hex(random_bytes(16)));
        $subscriber->setStatus($status);
        $this->app->getContainer()->get(SubscriberRepositoryInterface::class)->save($subscriber);

        return (int) $subscriber->getId();
    }

    /** @return int[] */
    private function enrolledIds(int $sequenceId): array
    {
        return array_map('intval', self::$db->fetchFirstColumn(
            'SELECT subscriber_id FROM ' . VL_DB_PREFIX . 'automation_enrollments WHERE sequence_id = ? ORDER BY subscriber_id',
            [$sequenceId],
        ));
    }

    /** @param array<string, string> $body */
    private function send(string $method, string $path, array $body = []): \Psr\Http\Message\ResponseInterface
    {
        unset($_SESSION['flash_success'], $_SESSION['flash_error']);

        return $this->app->handle(
            (new RequestFactory())->createRequest($method, $path)
                ->withHeader('X-CSRF-Token', 'test-token')
                ->withParsedBody($body),
        );
    }

    public function testBulkEnrollTakesActiveSubscribersOnce(): void
    {
        $sequenceId = $this->manualSequence();
        $active     = $this->subscriber('active');
        $pending    = $this->subscriber('pending');
        $body       = ['action' => 'enroll', 'ids' => $active . ',' . $pending, 'manual_sequence_id' => (string) $sequenceId];

        $this->assertSame(302, $this->send('POST', '/admin/bulk/subscribers', $body)->getStatusCode());
        $this->assertSame([$active], $this->enrolledIds($sequenceId));
        $this->assertNotEmpty($_SESSION['flash_success'] ?? null);
        $this->assertNotEmpty($_SESSION['flash_error'] ?? null);

        $this->send('POST', '/admin/bulk/subscribers', $body);
        $this->assertSame([$active], $this->enrolledIds($sequenceId));
        $this->assertArrayNotHasKey('flash_success', $_SESSION);
    }

    public function testEditFormEnrollsOnlyWhenAnAutomationIsChosen(): void
    {
        $sequenceId = $this->manualSequence();
        $id         = $this->subscriber('active');

        $this->send('PUT', '/admin/newsletter/subscribers/' . $id, ['status' => 'active', 'manual_sequence_id' => '']);
        $this->assertSame([], $this->enrolledIds($sequenceId));

        $this->send('PUT', '/admin/newsletter/subscribers/' . $id, ['status' => 'active', 'manual_sequence_id' => (string) $sequenceId]);
        $this->assertSame([$id], $this->enrolledIds($sequenceId));
    }

    public function testSubscriberScreenOffersManualAutomations(): void
    {
        $sequenceId = $this->manualSequence();
        $this->subscriber('active');

        $res  = $this->send('GET', '/admin/newsletter/subscribers');
        $html = (string) $res->getBody();

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(3, substr_count($html, 'name="manual_sequence_id"'));
        $this->assertSame(3, substr_count($html, '<option value="' . $sequenceId . '">Hand-picked'));
        $this->assertStringContainsString('enrollOpen = true', $html);
    }
}
