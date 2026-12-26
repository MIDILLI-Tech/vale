<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use ValeApp\Infrastructure\Persistence\DbalCommentRepository;
use ValeApp\Infrastructure\Persistence\DbalFormRepository;
use ValeApp\Infrastructure\Persistence\DbalWithdrawalRequestRepository;

/**
 * Data retention sweeps must only touch rows past their window: comments keep
 * their text but lose the author details, while spam/trash comments, form
 * submissions and withdrawal requests are hard-deleted.
 */
final class DbalRetentionRepositoryTest extends TestCase
{
    private static DbalConnection $db;

    public static function setUpBeforeClass(): void
    {
        $_ENV['DB_DRIVER'] = 'sqlite';
        putenv('DB_DRIVER=sqlite');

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
        try {
            self::$db->rollBack();
        } catch (\Throwable) {
        }
    }

    private function insertComment(string $status, int $daysAgo, string $body = 'A useful comment.'): int
    {
        self::$db->insert(VL_DB_PREFIX . 'comments', [
            'entity_type'  => 'post',
            'entity_id'    => 1,
            'author_name'  => 'Ada Lovelace',
            'author_email' => 'ada@example.com',
            'author_url'   => 'https://example.com',
            'author_ip'    => '203.0.113.7',
            'user_id'      => 5,
            'body'         => $body,
            'status'       => $status,
            'created_at'   => $this->daysAgo($daysAgo),
        ]);

        return (int) self::$db->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function commentRow(int $id): array
    {
        $row = self::$db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'comments WHERE id = ?',
            [$id],
        );

        self::assertNotFalse($row);

        return $row;
    }

    private function daysAgo(int $days): string
    {
        return (new DateTimeImmutable("-{$days} days"))->format('Y-m-d H:i:s');
    }

    private function createForm(): int
    {
        self::$db->insert(VL_DB_PREFIX . 'forms', [
            'name'     => 'Contact',
            'slug'     => 'contact',
            'fields'   => json_encode([]),
            'settings' => json_encode([]),
        ]);

        return (int) self::$db->lastInsertId();
    }

    private function insertSubmission(int $formId, int $daysAgo): int
    {
        self::$db->insert(VL_DB_PREFIX . 'form_submissions', [
            'form_id'         => $formId,
            'data'            => json_encode(['message' => 'Hello']),
            'submitter_email' => 'visitor@example.com',
            'created_at'      => $this->daysAgo($daysAgo),
        ]);

        return (int) self::$db->lastInsertId();
    }

    private function insertWithdrawal(string $reference, int $daysAgo): int
    {
        self::$db->insert(VL_DB_PREFIX . 'withdrawal_requests', [
            'order_number'   => 'ORD-100',
            'customer_name'  => 'Ada Lovelace',
            'customer_email' => 'ada@example.com',
            'reference'      => $reference,
            'status'         => 'completed',
            'created_at'     => $this->daysAgo($daysAgo),
        ]);

        return (int) self::$db->lastInsertId();
    }

    public function testAnonymizeOlderThanRemovesAuthorDetailsAndKeepsTheText(): void
    {
        $oldApproved = $this->insertComment('approved', 90, 'Old but useful.');
        $oldPending  = $this->insertComment('pending', 45);
        $recent      = $this->insertComment('approved', 2);
        $oldSpam     = $this->insertComment('spam', 90);

        $affected = (new DbalCommentRepository(self::$db))
            ->anonymizeOlderThan(['approved', 'pending'], new DateTimeImmutable('-30 days'));

        self::assertSame(2, $affected);

        foreach ([$oldApproved, $oldPending] as $id) {
            $row = $this->commentRow($id);
            self::assertSame('Anonymous', $row['author_name']);
            self::assertNull($row['author_email']);
            self::assertNull($row['author_url']);
            self::assertNull($row['author_ip']);
            self::assertNull($row['user_id']);
        }

        self::assertSame('Old but useful.', $this->commentRow($oldApproved)['body']);

        $fresh = $this->commentRow($recent);
        self::assertSame('Ada Lovelace', $fresh['author_name']);
        self::assertSame('ada@example.com', $fresh['author_email']);

        self::assertSame('Ada Lovelace', $this->commentRow($oldSpam)['author_name'], 'Spam is purged, never anonymized.');
    }

    public function testAnonymizeOlderThanIsIdempotent(): void
    {
        $this->insertComment('approved', 90);
        $repo = new DbalCommentRepository(self::$db);

        self::assertSame(1, $repo->anonymizeOlderThan(['approved'], new DateTimeImmutable('-30 days')));
        self::assertSame(0, $repo->anonymizeOlderThan(['approved'], new DateTimeImmutable('-30 days')));
    }

    public function testAnonymizeOlderThanWithoutStatusesDoesNothing(): void
    {
        $id = $this->insertComment('approved', 90);

        $affected = (new DbalCommentRepository(self::$db))
            ->anonymizeOlderThan([''], new DateTimeImmutable('-30 days'));

        self::assertSame(0, $affected);
        self::assertSame('Ada Lovelace', $this->commentRow($id)['author_name']);
    }

    public function testDeleteOlderThanOnlyRemovesTheGivenStatusBeforeTheCutoff(): void
    {
        $oldSpam     = $this->insertComment('spam', 90);
        $recentSpam  = $this->insertComment('spam', 2);
        $oldApproved = $this->insertComment('approved', 90);

        $repo     = new DbalCommentRepository(self::$db);
        $affected = $repo->deleteOlderThan('spam', new DateTimeImmutable('-30 days'));

        self::assertSame(1, $affected);
        self::assertNull($repo->findById($oldSpam));
        self::assertNotNull($repo->findById($recentSpam));
        self::assertNotNull($repo->findById($oldApproved));
    }

    public function testDeleteSubmissionsOlderThanOnlyRemovesExpiredSubmissions(): void
    {
        $form      = $this->createForm();
        $old       = $this->insertSubmission($form, 90);
        $recent    = $this->insertSubmission($form, 2);
        $repo      = new DbalFormRepository(self::$db);

        $affected = $repo->deleteSubmissionsOlderThan(new DateTimeImmutable('-30 days'));

        self::assertSame(1, $affected);
        self::assertSame(1, $repo->countSubmissions($form));

        $remaining = $repo->findAllSubmissions($form);
        self::assertCount(1, $remaining);
        self::assertSame($recent, $remaining[0]->getId());
        self::assertNotSame($old, $remaining[0]->getId());
    }

    public function testWithdrawalDeleteOlderThanOnlyRemovesExpiredRequests(): void
    {
        $old   = $this->insertWithdrawal('WD-OLD', 90);
        $fresh = $this->insertWithdrawal('WD-NEW', 2);
        $repo  = new DbalWithdrawalRequestRepository(self::$db);

        $affected = $repo->deleteOlderThan(new DateTimeImmutable('-30 days'));

        self::assertSame(1, $affected);
        self::assertNull($repo->findById($old));
        self::assertNotNull($repo->findById($fresh));
    }

    public function testWithdrawalDeleteOlderThanKeepsUndecidedRequests(): void
    {
        $open = $this->insertWithdrawal('WD-OPEN', 90);
        self::$db->update(VL_DB_PREFIX . 'withdrawal_requests', ['status' => 'pending'], ['id' => $open]);
        $repo = new DbalWithdrawalRequestRepository(self::$db);

        self::assertSame(0, $repo->deleteOlderThan(new DateTimeImmutable('-30 days')));
        self::assertNotNull($repo->findById($open));
    }

    public function testASavedWithdrawalCarriesItsReceiptTime(): void
    {
        $repo  = new DbalWithdrawalRequestRepository(self::$db);
        $saved = $repo->save(new \ValeApp\Domain\Shop\Entity\WithdrawalRequest('ORD-1', 'ada@example.com', 'WD-TIME'));

        self::assertNotNull($saved->getCreatedAt());
        self::assertSame(
            $saved->getCreatedAt()->format('Y-m-d H:i:s'),
            $repo->findByReference('WD-TIME')?->getCreatedAt()?->format('Y-m-d H:i:s'),
        );
    }
}
