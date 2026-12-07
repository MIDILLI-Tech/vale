<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Persistence;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Infrastructure\Persistence\DbalOrderRepository;

/**
 * Order numbers are random on purpose (no enumerable sequence), but they carry a
 * UNIQUE index: generation must never hand out a taken number and a rejected
 * insert must retry instead of breaking the checkout.
 */
#[CoversNothing]
final class DbalOrderRepositoryOrderNumberTest extends TestCase
{
    private const PATTERN = '/^ORD-[0-9A-F]{16}$/';

    private static string $testDbPath;
    private static array $billing = [
        'first_name' => 'Jane',
        'last_name'  => 'Doe',
        'email'      => 'customer@example.com',
        'city'       => 'Berlin',
        'postcode'   => '10115',
        'country'    => 'DE',
    ];

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_order_number_' . bin2hex(random_bytes(8)) . '.sqlite';

        $appKey            = bin2hex(random_bytes(32));
        $_ENV['APP_KEY']   = $appKey;
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME']   = self::$testDbPath;
        putenv('APP_KEY=' . $appKey);
        putenv('DB_DRIVER=sqlite');
        putenv('DB_NAME=' . self::$testDbPath);

        $phinxApp = new \Phinx\Console\PhinxApplication();
        $wrapper  = new \Phinx\Wrapper\TextWrapper($phinxApp, [
            'configuration' => dirname(__DIR__, 3) . '/phinx.php',
            'environment'   => 'default',
        ]);
        $wrapper->getMigrate();
    }

    public static function tearDownAfterClass(): void
    {
        gc_collect_cycles();
        clearstatcache();
        @unlink(self::$testDbPath);
        @unlink(self::$testDbPath . '-wal');
        @unlink(self::$testDbPath . '-shm');
    }

    private function repository(): DbalOrderRepository
    {
        $app = require dirname(__DIR__, 3) . '/bootstrap/app.php';

        return new DbalOrderRepository($app->getContainer()->get(DbalConnection::class));
    }

    public function testGeneratedOrderNumbersAreWellFormedAndUnique(): void
    {
        $repository = $this->repository();
        $seen       = [];

        for ($i = 0; $i < 300; $i++) {
            $number = $repository->generateOrderNumber();

            self::assertMatchesRegularExpression(self::PATTERN, $number);
            self::assertArrayNotHasKey($number, $seen, 'Generator reused an order number.');
            $seen[$number] = true;
        }
    }

    public function testGeneratorSkipsNumbersAlreadyStored(): void
    {
        $repository = $this->repository();

        $stored = [];
        for ($i = 0; $i < 25; $i++) {
            $order = new Order($repository->generateOrderNumber(), self::$billing);
            $repository->save($order);
            $stored[] = $order->getOrderNumber();
        }

        for ($i = 0; $i < 50; $i++) {
            self::assertNotContains($repository->generateOrderNumber(), $stored);
        }
    }

    public function testSaveReassignsTheNumberWhenTheUniqueIndexRejectsIt(): void
    {
        $repository = $this->repository();

        $taken = 'ORD-COLLISION0001';
        $repository->save(new Order($taken, self::$billing));

        $colliding = new Order($taken, ['email' => 'second@example.com'] + self::$billing);
        $repository->save($colliding);

        self::assertNotNull($colliding->getId(), 'The retried insert must persist the order.');
        self::assertNotSame($taken, $colliding->getOrderNumber());
        self::assertMatchesRegularExpression(self::PATTERN, $colliding->getOrderNumber());

        $reloaded = $repository->findById($colliding->getId());
        self::assertNotNull($reloaded);
        self::assertSame($colliding->getOrderNumber(), $reloaded->getOrderNumber());
        self::assertSame('second@example.com', $reloaded->getBilling()['email'] ?? null);
    }
}
