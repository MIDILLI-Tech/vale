<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPersistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Infrastructure\Persistence\DbalCampaignRepository;
use ValeApp\Infrastructure\Persistence\DbalTagRepository;

/**
 * Joined listings must qualify the ORDER BY column: both joined tables have
 * an `id` column, and MySQL rejects an unqualified sort with
 * "Column 'id' in order clause is ambiguous".
 */
final class JoinedSortSqlTest extends TestCase
{
    /** @param list<string> $sqls */
    private function connectionCapturingSql(array &$sqls): Connection
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql) use (&$sqls): array {
                $sqls[] = $sql;

                return [];
            },
        );
        $db->method('getDatabasePlatform')->willReturn(new MySQLPlatform());

        return $db;
    }

    public function testTagUsageListingQualifiesTheIdSortColumn(): void
    {
        $sqls = [];
        (new DbalTagRepository($this->connectionCapturingSql($sqls)))->findAllWithUsageCount(new Pagination(1, 20, 'id', 'asc'));

        self::assertStringContainsString('ORDER BY t.id ASC', $sqls[0] ?? '');
    }

    public function testSubscriberCampaignListingQualifiesTheIdSortColumn(): void
    {
        $sqls = [];
        (new DbalCampaignRepository($this->connectionCapturingSql($sqls)))->findBySubscriberId(7, new Pagination(1, 20, 'id', 'desc'));

        self::assertStringContainsString('ORDER BY c.id DESC', $sqls[0] ?? '');
    }
}
