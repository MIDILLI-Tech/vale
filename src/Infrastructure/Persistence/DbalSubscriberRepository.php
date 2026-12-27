<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Pagination;

final class DbalSubscriberRepository implements SubscriberRepositoryInterface
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function findById(int $id): ?Subscriber
    {
        $row = $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'newsletter_subscribers' . ' WHERE id = ?', [$id], [ParameterType::INTEGER]);
        if ($row === false) {
            return null;
        }
        return Subscriber::fromRow($row, $this->fetchTags((int) $row['id']));
    }

    public function findByEmail(string $email): ?Subscriber
    {
        // PostgreSQL and SQLite compare case-sensitively: new rows are stored in
        // lower case, older ones may carry the exact spelling that was entered.
        $normalized = strtolower(trim($email));
        $row        = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'newsletter_subscribers' . ' WHERE email IN (?, ?) OR LOWER(email) = ?'
            . ' ORDER BY CASE WHEN email = ? THEN 0 WHEN LOWER(email) = ? THEN 1 ELSE 2 END LIMIT 1',
            [$email, $normalized, $normalized, $email, $normalized],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
        if ($row === false) {
            return null;
        }
        return Subscriber::fromRow($row, $this->fetchTags((int) $row['id']));
    }

    public function findByToken(string $token): ?Subscriber
    {
        $row = $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'newsletter_subscribers' . ' WHERE token = ?', [$token], [ParameterType::STRING]);
        if ($row === false) {
            return null;
        }
        return Subscriber::fromRow($row, $this->fetchTags((int) $row['id']));
    }

    public function findByUserId(int $userId): ?Subscriber
    {
        $row = $this->db->fetchAssociative('SELECT * FROM ' . VL_DB_PREFIX . 'newsletter_subscribers' . ' WHERE user_id = ?', [$userId], [ParameterType::INTEGER]);
        if ($row === false) {
            return null;
        }
        return Subscriber::fromRow($row, $this->fetchTags((int) $row['id']));
    }

    /** @return Subscriber[] */
    public function findAll(Pagination $pagination, array $filters = []): array
    {
        [$where, $params, $types] = $this->buildWhere($filters, 's');
        $orderBy                  = $this->buildOrderBy($pagination);
        // Exactly one subscription per subscriber: a LEFT JOIN on every
        // matching row duplicates the subscriber (and breaks the paging) as
        // soon as the customer has more than one subscription record.
        // Trial rows used to be filtered out, so a customer who had switched
        // plans during a trial kept showing an older cancelled subscription.
        // The live statuses win over historical ones, then the newest row.
        $sql                      = 'SELECT s.*, us.expires_at AS subscription_expires_at, mp.name AS subscription_plan_name, us.status AS subscription_status FROM ' . VL_DB_PREFIX . 'newsletter_subscribers' . ' s'
            . ' LEFT JOIN ' . VL_DB_PREFIX . 'user_subscriptions' . ' us ON us.id = ('
            . 'SELECT us2.id FROM ' . VL_DB_PREFIX . 'user_subscriptions' . ' us2'
            . ' WHERE us2.user_id = s.user_id AND us2.status IN (?, ?, ?, ?, ?, ?)'
            . ' ORDER BY CASE WHEN us2.status IN (?, ?, ?) THEN 0 ELSE 1 END, us2.id DESC LIMIT 1)'
            . ' LEFT JOIN ' . VL_DB_PREFIX . 'membership_plans' . ' mp ON mp.id = us.plan_id'
            . $where . $orderBy . ' LIMIT ? OFFSET ?';
        $statuses = ['active', 'trialing', 'past_due', 'cancelling', 'cancelled', 'expired'];
        array_unshift($params, ...array_merge($statuses, ['active', 'trialing', 'past_due']));
        array_unshift($types, ...array_fill(0, 9, ParameterType::STRING));
        $params[] = $pagination->perPage;
        $params[] = $pagination->offset;
        $types[]  = ParameterType::INTEGER;
        $types[]  = ParameterType::INTEGER;
        $rows     = $this->db->fetchAllAssociative($sql, $params, $types);
        return $this->hydrateAll($rows);
    }

    public function count(array $filters = []): int
    {
        [$where, $params, $types] = $this->buildWhere($filters, 's');
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'newsletter_subscribers' . ' s' . $where,
            $params,
            $types,
        );
    }

    /** @return Subscriber[] */
    public function findActive(
        ?string $tag = null,
        ?int $sourceFormId = null,
        ?int $minOrders = null,
        ?int $maxOrders = null,
        ?int $minOpenRate = null,
        ?int $maxOpenRate = null,
        ?int $minClickRate = null,
        ?int $maxClickRate = null
    ): array {
        [$join, $wheres, $params, $types] = $this->buildActiveWhere($tag, $sourceFormId, $minOrders, $maxOrders, $minOpenRate, $maxOpenRate, $minClickRate, $maxClickRate);
        $sql                              = 'SELECT s.* FROM ' . VL_DB_PREFIX . 'newsletter_subscribers' . ' s'
            . $join . ' WHERE ' . implode(' AND ', $wheres);
        // Deterministic ID order: queue resume logic skips by last processed subscriber ID.
        $sql .= ' ORDER BY s.id ASC';
        $rows = $this->db->fetchAllAssociative($sql, $params, $types);
        return $this->hydrateAll($rows);
    }

    public function countActive(
        ?string $tag = null,
        ?int $sourceFormId = null,
        ?int $minOrders = null,
        ?int $maxOrders = null,
        ?int $minOpenRate = null,
        ?int $maxOpenRate = null,
        ?int $minClickRate = null,
        ?int $maxClickRate = null
    ): int {
        [$join, $wheres, $params, $types] = $this->buildActiveWhere($tag, $sourceFormId, $minOrders, $maxOrders, $minOpenRate, $maxOpenRate, $minClickRate, $maxClickRate);
        $sql                              = 'SELECT COUNT(DISTINCT s.id) FROM ' . VL_DB_PREFIX . 'newsletter_subscribers' . ' s'
            . $join . ' WHERE ' . implode(' AND ', $wheres);
        return (int) $this->db->fetchOne($sql, $params, $types);
    }

    /**
     * Shared WHERE builder for the active-subscriber audience queries.
     *
     * @return array{string, string[], array, array}
     */
    private function buildActiveWhere(
        ?string $tag,
        ?int $sourceFormId,
        ?int $minOrders,
        ?int $maxOrders,
        ?int $minOpenRate,
        ?int $maxOpenRate,
        ?int $minClickRate,
        ?int $maxClickRate
    ): array {
        $join   = '';
        $wheres = ['s.status = ?'];
        $params = ['active'];
        $types  = [ParameterType::STRING];

        if ($tag !== null) {
            // The campaign form stores several tags comma-separated (any match).
            $tagList  = array_values(array_filter(array_map('trim', explode(',', $tag)), static fn (string $t): bool => $t !== '')) ?: [$tag];
            $wheres[] = 'EXISTS (SELECT 1 FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags'
                . ' t WHERE t.subscriber_id = s.id AND t.tag IN (' . implode(',', array_fill(0, count($tagList), '?')) . '))';
            foreach ($tagList as $tagName) {
                $params[] = $tagName;
                $types[]  = ParameterType::STRING;
            }
        }
        if ($sourceFormId !== null) {
            $wheres[] = 's.source_form_id = ?';
            $params[] = $sourceFormId;
            $types[]  = ParameterType::INTEGER;
        }
        if ($minOrders !== null) {
            $wheres[] = 'COALESCE((SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'orders' . ' WHERE user_id = s.user_id AND status = ?), 0) >= ?';
            $params[] = 'completed';
            $params[] = $minOrders;
            $types[]  = ParameterType::STRING;
            $types[]  = ParameterType::INTEGER;
        }
        if ($maxOrders !== null) {
            $wheres[] = 'COALESCE((SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'orders' . ' WHERE user_id = s.user_id AND status = ?), 0) <= ?';
            $params[] = 'completed';
            $params[] = $maxOrders;
            $types[]  = ParameterType::STRING;
            $types[]  = ParameterType::INTEGER;
        }

        if ($minOpenRate !== null) {
            $wheres[] = '(SELECT CASE WHEN COUNT(r1.id) = 0 THEN 0 ELSE (COUNT(r1.opened_at) * 100.0 / COUNT(r1.id)) END '
                . ' FROM ' . VL_DB_PREFIX . 'newsletter_campaign_recipients r1 WHERE r1.subscriber_id = s.id) >= ?';
            $params[] = $minOpenRate;
            $types[]  = ParameterType::INTEGER;
        }

        if ($maxOpenRate !== null) {
            $wheres[] = '(SELECT CASE WHEN COUNT(r1b.id) = 0 THEN 0 ELSE (COUNT(r1b.opened_at) * 100.0 / COUNT(r1b.id)) END '
                . ' FROM ' . VL_DB_PREFIX . 'newsletter_campaign_recipients r1b WHERE r1b.subscriber_id = s.id) <= ?';
            $params[] = $maxOpenRate;
            $types[]  = ParameterType::INTEGER;
        }

        if ($minClickRate !== null) {
            $wheres[] = '(SELECT CASE WHEN COUNT(r2.id) = 0 THEN 0 ELSE (SUM(CASE WHEN r2.clicks_count > 0 THEN 1 ELSE 0 END) * 100.0 / COUNT(r2.id)) END '
                . ' FROM ' . VL_DB_PREFIX . 'newsletter_campaign_recipients r2 WHERE r2.subscriber_id = s.id) >= ?';
            $params[] = $minClickRate;
            $types[]  = ParameterType::INTEGER;
        }

        if ($maxClickRate !== null) {
            $wheres[] = '(SELECT CASE WHEN COUNT(r2b.id) = 0 THEN 0 ELSE (SUM(CASE WHEN r2b.clicks_count > 0 THEN 1 ELSE 0 END) * 100.0 / COUNT(r2b.id)) END '
                . ' FROM ' . VL_DB_PREFIX . 'newsletter_campaign_recipients r2b WHERE r2b.subscriber_id = s.id) <= ?';
            $params[] = $maxClickRate;
            $types[]  = ParameterType::INTEGER;
        }

        return [$join, $wheres, $params, $types];
    }

    public function save(Subscriber $subscriber): Subscriber
    {
        // Row and tags belong together: a failing tag insert must not leave
        // the subscriber behind with all tags deleted.
        $this->db->transactional(function () use ($subscriber): void {
            $this->persist($subscriber);
        });

        return $subscriber;
    }

    private function persist(Subscriber $subscriber): void
    {
        $name = $subscriber->getName();
        $data = [
            'email'           => $subscriber->getEmail(),
            'name'            => $name !== null ? mb_substr($name, 0, 255) : null,
            'status'          => $subscriber->getStatus(),
            'token'           => $subscriber->getToken(),
            'ip_address'      => $subscriber->getIpAddress(),
            'source_form_id'  => $subscriber->getSourceFormId(),
            'user_id'         => $subscriber->getUserId(),
            'tier'            => $subscriber->getTier(),
            'confirmed_at'    => $subscriber->getConfirmedAt()?->format('Y-m-d H:i:s'),
        ];

        if ($subscriber->getId() === null) {
            $data['subscribed_at'] = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $data['created_at']    = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $this->db->insert(VL_DB_PREFIX . 'newsletter_subscribers', $data);
            $subscriber->setId((int) $this->db->lastInsertId());
        } else {
            $this->db->update(VL_DB_PREFIX . 'newsletter_subscribers', $data, ['id' => $subscriber->getId()]);
        }

        // Sync tags
        $id = $subscriber->getId();
        $this->db->delete(VL_DB_PREFIX . 'newsletter_subscriber_tags', ['subscriber_id' => $id]);
        $stored = [];
        foreach ($subscriber->getTags() as $tag) {
            $tag = mb_substr(trim((string) $tag), 0, 100);
            // The unique index follows the column collation, which ignores case on MySQL.
            $key = mb_strtolower($tag);
            if ($tag === '' || isset($stored[$key])) {
                continue;
            }
            $stored[$key] = true;
            $this->db->insert(VL_DB_PREFIX . 'newsletter_subscriber_tags', ['subscriber_id' => $id, 'tag' => $tag]);
        }
    }

    public function delete(int $id): void
    {
        $this->db->transactional(function () use ($id): void {
            $this->db->delete(VL_DB_PREFIX . 'newsletter_subscriber_tags', ['subscriber_id' => $id]);
            $this->db->delete(VL_DB_PREFIX . 'newsletter_campaign_recipients', ['subscriber_id' => $id]);
            $this->db->delete(VL_DB_PREFIX . 'automation_enrollments', ['subscriber_id' => $id]);
            $this->db->delete(VL_DB_PREFIX . 'newsletter_subscribers', ['id' => $id]);
        });
    }

    /** @return string[] All unique tag names across all subscribers */
    public function getAllTags(): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT DISTINCT tag FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags' . ' ORDER BY tag ASC'
        );
        return array_column($rows, 'tag');
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return Subscriber[]
     */
    private function hydrateAll(array $rows): array
    {
        $tags = [];
        foreach (array_chunk($rows, 500) as $chunk) {
            $ids     = array_map(static fn (array $row): int => (int) $row['id'], $chunk);
            $tagRows = $this->db->fetchAllAssociative(
                'SELECT subscriber_id, tag FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags'
                . ' WHERE subscriber_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id ASC',
                $ids,
                array_fill(0, count($ids), ParameterType::INTEGER),
            );
            foreach ($tagRows as $tagRow) {
                $tags[(int) $tagRow['subscriber_id']][] = $tagRow['tag'];
            }
        }

        return array_map(
            static fn (array $row): Subscriber => Subscriber::fromRow($row, $tags[(int) $row['id']] ?? []),
            $rows,
        );
    }

    /** @return string[] */
    private function fetchTags(int $subscriberId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT tag FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags' . ' WHERE subscriber_id = ?',
            [$subscriberId],
            [ParameterType::INTEGER],
        );
        return array_column($rows, 'tag');
    }

    /** @return array{0: string, 1: array<mixed>, 2: array<mixed>} */
    private function buildWhere(array $filters, string $alias = ''): array
    {
        $conditions = [];
        $params     = [];
        $types      = [];
        $p          = $alias !== '' ? $alias . '.' : '';

        if (!empty($filters['status'])) {
            $conditions[] = $p . 'status = ?';
            $params[]     = $filters['status'];
            $types[]      = ParameterType::STRING;
        }
        if (!empty($filters['search'])) {
            $conditions[] = '(LOWER(' . $p . 'email) LIKE LOWER(?)' . LikePattern::ESCAPE
                . ' OR LOWER(' . $p . 'name) LIKE LOWER(?)' . LikePattern::ESCAPE
                . ' OR EXISTS (SELECT 1 FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags'
                . ' st WHERE st.subscriber_id = ' . $p . 'id AND LOWER(st.tag) LIKE LOWER(?)' . LikePattern::ESCAPE . '))';
            $term     = LikePattern::contains((string) $filters['search']);
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $types[]  = ParameterType::STRING;
            $types[]  = ParameterType::STRING;
            $types[]  = ParameterType::STRING;
        }

        $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
        return [$where, $params, $types];
    }

    /**
     * Sorting by tags resolves to the alphabetically first tag of each
     * subscriber — the tags table holds many rows per subscriber, so it
     * cannot be part of the plain column whitelist.
     */
    private function buildOrderBy(Pagination $pagination): string
    {
        if ($pagination->sortBy === 'tags') {
            $dir = strtoupper($pagination->sortDir) === 'ASC' ? 'ASC' : 'DESC';
            return ' ORDER BY COALESCE((SELECT MIN(tg.tag) FROM ' . VL_DB_PREFIX . 'newsletter_subscriber_tags'
                . ' tg WHERE tg.subscriber_id = s.id), \'\') ' . $dir;
        }
        return $pagination->orderByClause(
            ['id', 'email', 'status', 'created_at'],
            'id DESC',
            's',
        );
    }
}
