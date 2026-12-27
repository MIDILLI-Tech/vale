<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\Shop\Entity\WithdrawalRequest;
use ValeApp\Domain\Shop\Repository\WithdrawalRequestRepositoryInterface;

final class DbalWithdrawalRequestRepository implements WithdrawalRequestRepositoryInterface
{
    public function __construct(
        private readonly Connection $db,
    ) {
    }

    public function findById(int $id): ?WithdrawalRequest
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'withdrawal_requests WHERE id = ?',
            [$id],
            [ParameterType::INTEGER],
        );

        return $row === false ? null : WithdrawalRequest::fromRow($row);
    }

    public function findByReference(string $reference): ?WithdrawalRequest
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'withdrawal_requests WHERE reference = ?',
            [$reference],
            [ParameterType::STRING],
        );

        return $row === false ? null : WithdrawalRequest::fromRow($row);
    }

    public function findOpenByOrderAndEmail(string $orderNumber, string $email): ?WithdrawalRequest
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'withdrawal_requests'
            . " WHERE order_number = ? AND LOWER(customer_email) = ? AND status IN ('pending', 'accepted', 'completed')"
            . ' ORDER BY id DESC',
            [$orderNumber, mb_strtolower(trim($email))],
            [ParameterType::STRING, ParameterType::STRING],
        );

        return $row === false ? null : WithdrawalRequest::fromRow($row);
    }

    /** @return WithdrawalRequest[] */
    public function findAll(Pagination $pagination, array $filters = []): array
    {
        [$where, $params, $types] = $this->buildWhere($filters);
        $orderBy                  = $pagination->orderByClause(
            ['id', 'reference', 'order_number', 'status', 'created_at'],
            'created_at DESC',
        );

        $params[] = $pagination->perPage;
        $params[] = $pagination->offset;
        $types[]  = ParameterType::INTEGER;
        $types[]  = ParameterType::INTEGER;

        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'withdrawal_requests' . $where . $orderBy . ' LIMIT ? OFFSET ?',
            $params,
            $types,
        );

        return array_map(static fn (array $row): WithdrawalRequest => WithdrawalRequest::fromRow($row), $rows);
    }

    public function count(array $filters = []): int
    {
        [$where, $params, $types] = $this->buildWhere($filters);

        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'withdrawal_requests' . $where,
            $params,
            $types,
        );
    }

    /** @return array<string, int> */
    public function countByStatus(): array
    {
        $rows   = $this->db->fetchAllAssociative(
            'SELECT status, COUNT(*) AS total FROM ' . VL_DB_PREFIX . 'withdrawal_requests GROUP BY status',
        );
        $counts = array_fill_keys(WithdrawalRequest::STATUSES, 0);

        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) $row['total'];
            }
        }

        return $counts;
    }

    /**
     * @param int[] $orderIds
     * @return array<int, array{total: int, status: string}>
     */
    public function summariesForOrders(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(
            array_map('intval', $orderIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($orderIds === []) {
            return [];
        }

        $summaries = [];
        foreach (array_chunk($orderIds, 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $rows         = $this->db->fetchAllAssociative(
                'SELECT order_id, status FROM ' . VL_DB_PREFIX . 'withdrawal_requests'
                . ' WHERE order_id IN (' . $placeholders . ')'
                . ' ORDER BY created_at DESC, id DESC',
                $chunk,
                array_fill(0, count($chunk), ParameterType::INTEGER),
            );

            foreach ($rows as $row) {
                $orderId = (int) $row['order_id'];
                if (!isset($summaries[$orderId])) {
                    // Rows arrive newest first, so the first hit is the latest
                    // declaration and the one whose status the badge shows.
                    $summaries[$orderId] = ['total' => 0, 'status' => (string) $row['status']];
                }
                $summaries[$orderId]['total']++;
            }
        }

        return $summaries;
    }

    public function save(WithdrawalRequest $request): WithdrawalRequest
    {
        $data = [
            'order_id'       => $request->getOrderId(),
            'order_number'   => $request->getOrderNumber(),
            'customer_name'  => $request->getCustomerName(),
            'customer_email' => $request->getCustomerEmail(),
            'items'          => $request->getItems() === []
                ? null
                : (string) json_encode($request->getItems(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'items_note'         => $request->getItemsNote(),
            'reason'             => $request->getReason(),
            'status'             => $request->getStatus(),
            'reference'          => $request->getReference(),
            'locale'             => $request->getLocale(),
            'source'             => $request->getSource(),
            'admin_note'         => $request->getAdminNote(),
            'ip_address'         => $request->getIpAddress(),
            'deadline_at'        => $request->getDeadlineAt()?->format('Y-m-d H:i:s'),
            'deadline_estimated' => $request->isDeadlineEstimated() ? 1 : 0,
            'processed_at'       => $request->getProcessedAt()?->format('Y-m-d H:i:s'),
            'updated_at'         => date('Y-m-d H:i:s'),
        ];

        if ($request->isNew()) {
            // The confirmation states when the declaration was received.
            $request->setCreatedAt(new DateTimeImmutable());
            $data['created_at'] = $request->getCreatedAt()?->format('Y-m-d H:i:s');
            $this->db->insert(VL_DB_PREFIX . 'withdrawal_requests', $data);
            $request->setId((int) $this->db->lastInsertId());

            return $request;
        }

        $this->db->update(VL_DB_PREFIX . 'withdrawal_requests', $data, ['id' => (int) $request->getId()]);

        return $request;
    }

    /** An undecided declaration is still an open legal claim and is kept. */
    public function deleteOlderThan(DateTimeImmutable $before): int
    {
        return (int) $this->db->executeStatement(
            'DELETE FROM ' . VL_DB_PREFIX . 'withdrawal_requests' . ' WHERE created_at < ? AND status <> ?',
            [$before->format('Y-m-d H:i:s'), WithdrawalRequest::STATUS_PENDING],
            [ParameterType::STRING, ParameterType::STRING],
        );
    }

    /**
     * @return array{0: string, 1: list<mixed>, 2: list<int>}
     */
    private function buildWhere(array $filters): array
    {
        $conditions = [];
        $params     = [];
        $types      = [];

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && in_array($status, WithdrawalRequest::STATUSES, true)) {
            $conditions[] = 'status = ?';
            $params[]     = $status;
            $types[]      = ParameterType::STRING;
        }

        $orderId = (int) ($filters['order_id'] ?? 0);
        if ($orderId > 0) {
            $conditions[] = 'order_id = ?';
            $params[]     = $orderId;
            $types[]      = ParameterType::INTEGER;
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $conditions[] = '(reference LIKE ?' . LikePattern::ESCAPE
                . ' OR order_number LIKE ?' . LikePattern::ESCAPE
                . ' OR customer_email LIKE ?' . LikePattern::ESCAPE
                . ' OR customer_name LIKE ?' . LikePattern::ESCAPE . ')';
            $like         = LikePattern::contains($search);
            array_push($params, $like, $like, $like, $like);
            array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
        }

        return [
            $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions),
            $params,
            $types,
        ];
    }
}
