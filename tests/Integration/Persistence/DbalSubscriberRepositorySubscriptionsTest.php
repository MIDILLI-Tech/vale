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

    public function testATrialSubscriptionOutranksAnOlderCancelledOne(): void
    {
        $userId  = 907;
        $oldPlan = $this->insertPlan('Old Plan', 'old-plan');
        $newPlan = $this->insertPlan('E2E Stripe Test', 'e2e-plan');

        $this->insertSubscriber('trial-switch@example.com', $userId);

        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $oldPlan,
            'status'                  => 'cancelled',
            'gateway'                 => 'stripe',
            'gateway_subscription_id' => 'sub_trial_old',
        ]);
        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => $userId,
            'plan_id'                 => $oldPlan,
            'status'                  => 'trialing',
            'gateway'                 => 'stripe',
            'gateway_subscription_id' => 'sub_trial_current',
        ]);
        $currentId = (int) self::$db->lastInsertId();

        // A Stripe plan change rewrites the running row in place.
        self::$db->update(VL_DB_PREFIX . 'user_subscriptions', ['plan_id' => $newPlan], ['id' => $currentId]);

        $subscriber = (new DbalSubscriberRepository(self::$db))->findAll(new Pagination(1, 20))[0];

        self::assertSame('trialing', $subscriber->getSubscriptionStatus());
        self::assertSame('E2E Stripe Test', $subscriber->getSubscriptionPlanName());
    }

    public function testPaginationAndTotalsStayCorrectWithTheSubscriptionJoin(): void
    {
        $planId = $this->insertPlan();

        $this->insertSubscriber('multi@example.com', 902);
        $this->insertSubscriber('second@example.com', 903);
        $this->insertSubscriber('third@example.com', 904);

        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => 902,
            'plan_id'                 => $planId,
            'status'                  => 'cancelled',
            'gateway'                 => 'stripe',
            'gateway_subscription_id' => 'sub_page_old',
        ]);
        self::$db->insert(VL_DB_PREFIX . 'user_subscriptions', [
            'user_id'                 => 902,
            'plan_id'                 => $planId,
            'status'                  => 'active',
            'gateway'                 => 'stripe',
            'gateway_subscription_id' => 'sub_page_current',
        ]);

        $repository = new DbalSubscriberRepository(self::$db);

        $firstPage  = $repository->findAll(new Pagination(1, 2));
        $secondPage = $repository->findAll(new Pagination(2, 2));

        self::assertCount(2, $firstPage);
        self::assertCount(1, $secondPage);
        self::assertSame(
            3,
            count(array_unique(array_map(
                static fn ($subscriber): int => (int) $subscriber->getId(),
                [...$firstPage, ...$secondPage],
            ))),
            'Pages must not repeat a subscriber or skip one.',
        );

        self::assertSame(3, $repository->count());
        self::assertSame(3, $repository->count(['status' => 'active']));

        // Sorting by a tag column uses its own subquery; it must not multiply
        // rows either.
        self::assertCount(3, $repository->findAll(new Pagination(1, 10, 'tags', 'asc')));
    }

    public function testFilteredTotalMatchesTheFilteredRows(): void
    {
        $this->insertSubscriber('find-me@example.com', 905);
        $this->insertSubscriber('other@example.com', 906);

        $repository = new DbalSubscriberRepository(self::$db);
        $filters    = ['search' => 'find-me'];

        self::assertSame(1, $repository->count($filters));
        self::assertCount(1, $repository->findAll(new Pagination(1, 10), $filters));
    }

    private function insertSubscriber(string $email, int $userId): void
    {
        self::$db->insert(VL_DB_PREFIX . 'newsletter_subscribers', [
            'user_id' => $userId,
            'email'   => $email,
            'status'  => 'active',
            'tier'    => 'free',
            'token'   => bin2hex(random_bytes(8)),
        ]);
    }

    private function insertPlan(string $name = 'Multi Plan', string $slug = 'multi-plan'): int
    {
        self::$db->insert(VL_DB_PREFIX . 'membership_plans', [
            'name'          => $name,
            'slug'          => $slug,
            'price'         => '9.99',
            'plan_interval' => 'monthly',
            'gateway'       => 'stripe',
            'tag'           => $slug,
        ]);

        return (int) self::$db->lastInsertId();
    }
}
