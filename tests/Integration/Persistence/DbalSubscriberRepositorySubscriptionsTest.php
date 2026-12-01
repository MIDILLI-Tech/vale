<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Persistence;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Infrastructure\Persistence\DbalSubscriberRepository;

/**
 * A customer can hold several subscription records (a cancelled one next to a
 * running one). The subscriber list must still show the subscriber once.
 */
final class DbalSubscriberRepositorySubscriptionsTest extends TestCase
{
    private const EMAIL = 'multi-sub@example.com';

    private static DbalConnection $db;

    public static function setUpBeforeClass(): void
    {
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = sys_get_temp_dir() . '/vl_subscribers_' . bin2hex(random_bytes(8)) . '.sqlite';
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . $_ENV['DB_NAME']);

        if (!defined('VL_DB_PREFIX')) {
            define('VL_DB_PREFIX', 'vl_');
        }

        self::$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $config                                = Config::fromPhp(dirname(__DIR__, 3) . '/phinx.php');
        $environments                          = $config['environments'];
        $environments['default']['connection'] = self::$db->getNativeConnection();
        $config['environments']                = $environments;

        $manager = new Manager($config, new ArrayInput([]), new NullOutput());
        $manager->migrate('default');
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$db)) {
            try {
                self::$db->close();
            } catch (\Throwable) {
            }
        }
    }

    protected function setUp(): void
    {
        self::$db->beginTransaction();
    }

    protected function tearDown(): void
    {
        self::$db->rollBack();
    }

    public function testASubscriberWithTwoSubscriptionsIsListedOnce(): void
    {
        $userId = 901;
        $planId = $this->insertPlan();

        self::$db->insert(VL_DB_PREFIX . 'newsletter_subscribers', [
            'user_id' => $userId,
            'email'   => self::EMAIL,
            'name'    => 'Multi Sub',
            'status'  => 'active',
            'tier'    => 'free',
            'token'   => bin2hex(random_bytes(8)),
        ]);

        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $planId,
            'status'                  => 'cancelled',
            'gateway'                 => 'stripe',
            'gateway_subscription_id' => 'sub_old',
        ]);
        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $planId,
            'status'                  => 'cancelling',
            'gateway'                 => 'stripe',
            'gateway_subscription_id' => 'sub_current',
        ]);

        $repository = new DbalSubscriberRepository(self::$db);

        $subscribers = $repository->findAll(new Pagination(1, 20));
        self::assertCount(1, $subscribers, 'One subscriber row must not be multiplied by its subscriptions.');
        self::assertSame(self::EMAIL, $subscribers[0]->getEmail());
        self::assertSame(
            'cancelling',
            $subscribers[0]->getSubscriptionStatus(),
            'The most recent subscription is the one shown in the list.',
        );

        self::assertSame(1, $repository->count());
    }

    private function insertPlan(): int
    {
        self::$db->insert(VL_DB_PREFIX . 'membership_plans', [
            'name'          => 'Multi Plan',
            'slug'          => 'multi-plan',
            'price'         => '9.99',
            'plan_interval' => 'monthly',
            'gateway'       => 'stripe',
            'tag'           => 'multi-plan',
        ]);

        return (int) self::$db->lastInsertId();
    }
}
