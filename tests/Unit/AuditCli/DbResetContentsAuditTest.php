<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ValeApp\App\Commands\DbResetCommand;

#[CoversNothing]
final class DbResetContentsAuditTest extends TestCase
{
    public function testContentsResetAlsoClearsInvoicesWithdrawalsAndPriceHistory(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $p  = VL_DB_PREFIX;
        $db->executeStatement("CREATE TABLE {$p}orders (id INTEGER PRIMARY KEY, status TEXT)");
        $db->executeStatement("CREATE TABLE {$p}invoices (id INTEGER PRIMARY KEY, order_id INTEGER, invoice_number TEXT)");
        $db->executeStatement("CREATE TABLE {$p}withdrawal_requests (id INTEGER PRIMARY KEY, order_id INTEGER, status TEXT)");
        $db->executeStatement("CREATE TABLE {$p}product_price_history (id INTEGER PRIMARY KEY, product_id INTEGER, price REAL)");
        $db->insert("{$p}orders", ['id' => 1, 'status' => 'paid']);
        $db->insert("{$p}invoices", ['id' => 1, 'order_id' => 1, 'invoice_number' => 'INV-1']);
        $db->insert("{$p}withdrawal_requests", ['id' => 1, 'order_id' => 1, 'status' => 'pending']);
        $db->insert("{$p}product_price_history", ['id' => 1, 'product_id' => 1, 'price' => 10.0]);

        $command = new DbResetCommand($db);
        $method  = new \ReflectionMethod($command, 'truncateTables');
        $method->invoke($command, true, false, false);

        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM {$p}orders"));
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM {$p}invoices"));
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM {$p}withdrawal_requests"));
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM {$p}product_price_history"));
    }
}
