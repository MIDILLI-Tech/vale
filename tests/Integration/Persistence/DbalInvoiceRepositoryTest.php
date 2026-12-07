<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Persistence;

use Doctrine\DBAL\Connection as DbalConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Shop\Entity\Invoice;
use ValeApp\Infrastructure\Persistence\DbalInvoiceRepository;

/**
 * Invoices are append-only: every row keeps its own unique number and a
 * correction is a new row pointing at the document it supersedes.
 */
#[CoversNothing]
final class DbalInvoiceRepositoryTest extends TestCase
{
    private const PATTERN = '/^INV-[0-9A-F]{16}$/';

    private static string $testDbPath;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = sys_get_temp_dir() . '/vl_invoice_' . bin2hex(random_bytes(8)) . '.sqlite';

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

    private function repository(): DbalInvoiceRepository
    {
        $app = require dirname(__DIR__, 3) . '/bootstrap/app.php';

        return new DbalInvoiceRepository($app->getContainer()->get(DbalConnection::class));
    }

    private function invoice(int $orderId = 900, string $orderNumber = 'ORD-TEST-1'): Invoice
    {
        $invoice = new Invoice($this->repository()->nextInvoiceNumber(), $orderId, $orderNumber);
        $invoice->setCurrency('EUR');
        $invoice->setTotal(184.99);
        $invoice->setTax(29.54);
        $invoice->setSnapshot(['invoice_number' => $invoice->getInvoiceNumber()]);
        $invoice->setIssuedAt(new \DateTimeImmutable('2026-12-07 10:00:00'));

        return $invoice;
    }

    public function testGeneratedNumbersAreUniqueAndWellFormed(): void
    {
        $repository = $this->repository();
        $seen       = [];

        for ($i = 0; $i < 100; $i++) {
            $number = $repository->nextInvoiceNumber();

            self::assertMatchesRegularExpression(self::PATTERN, $number);
            self::assertArrayNotHasKey($number, $seen);
            $seen[$number] = true;
        }
    }

    public function testSavePersistsTheFrozenDocumentAndItCanBeReadBack(): void
    {
        $repository = $this->repository();
        $invoice    = $this->invoice(901, 'ORD-TEST-901');

        $repository->save($invoice);

        self::assertNotNull($invoice->getId());
        $loaded = $repository->findByInvoiceNumber($invoice->getInvoiceNumber());

        self::assertNotNull($loaded);
        self::assertSame('ORD-TEST-901', $loaded->getOrderNumber());
        self::assertEqualsWithDelta(184.99, $loaded->getTotal(), 0.001);
        self::assertEqualsWithDelta(29.54, $loaded->getTax(), 0.001);
        self::assertSame('2026-12-07', $loaded->getIssuedAt()?->format('Y-m-d'));
        self::assertSame(1, $loaded->getRevision());
        self::assertFalse($loaded->isCorrection());
    }

    public function testAnUpdatedInvoiceIsRejected(): void
    {
        $repository = $this->repository();
        $invoice    = $this->invoice(902, 'ORD-TEST-902');
        $repository->save($invoice);

        $this->expectException(\LogicException::class);
        $repository->save($invoice);
    }

    public function testACorrectionIsANewRowThatPointsAtTheOriginal(): void
    {
        $repository = $this->repository();
        $original   = $this->invoice(903, 'ORD-TEST-903');
        $repository->save($original);

        $correction = new Invoice($repository->nextInvoiceNumber(), 903, 'ORD-TEST-903');
        $correction->setRevision(2);
        $correction->corrects((int) $original->getId());
        $correction->setTotal(170.00);
        $correction->setTax(27.15);
        $repository->save($correction);

        $versions = $repository->findByOrderId(903);
        self::assertCount(2, $versions);
        self::assertSame(1, $versions[0]->getRevision());
        self::assertSame(2, $versions[1]->getRevision());
        self::assertTrue($versions[1]->isCorrection());
        self::assertSame($original->getId(), $versions[1]->getCorrectsInvoiceId());

        $latest = $repository->findLatestByOrderId(903);
        self::assertNotNull($latest);
        self::assertSame($correction->getInvoiceNumber(), $latest->getInvoiceNumber());
    }

    public function testSaveRetriesWithAFreshNumberWhenTheUniqueIndexRejectsIt(): void
    {
        $repository = $this->repository();

        $taken = $repository->nextInvoiceNumber();
        $first = new Invoice($taken, 904, 'ORD-TEST-904');
        $repository->save($first);

        $colliding = new Invoice($taken, 905, 'ORD-TEST-905');
        $repository->save($colliding);

        self::assertNotNull($colliding->getId());
        self::assertNotSame($taken, $colliding->getInvoiceNumber());
        self::assertMatchesRegularExpression(self::PATTERN, $colliding->getInvoiceNumber());
    }
}
