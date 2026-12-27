<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use ValeApp\Domain\Content\Entity\ContentType;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;

final class DbalContentTypeRepository implements ContentTypeRepositoryInterface
{
    /**
     * Slug lookups of this request; one page render asks for the same type
     * several times (routing, prefixes, sidebar, template).
     *
     * @var array<string, ?ContentType>
     */
    private array $bySlug = [];

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    public function findById(int $id): ?ContentType
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'content_types' . ' WHERE id = ?',
            [$id],
            [ParameterType::INTEGER],
        );

        return $row !== false ? ContentType::fromRow($row) : null;
    }

    public function findBySlug(Slug $slug): ?ContentType
    {
        $key = (string) $slug;

        if (!array_key_exists($key, $this->bySlug)) {
            $row = $this->db->fetchAssociative(
                'SELECT * FROM ' . VL_DB_PREFIX . 'content_types' . ' WHERE slug = ?',
                [$key],
                [ParameterType::STRING],
            );
            $this->bySlug[$key] = $row !== false ? ContentType::fromRow($row) : null;
        }

        // Callers may edit the entity before saving it — hand out a copy.
        $type = $this->bySlug[$key];

        return $type !== null ? clone $type : null;
    }

    /** @inheritDoc */
    public function findAll(): array
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT * FROM ' . VL_DB_PREFIX . 'content_types ORDER BY name ASC'
            );

            return array_map(fn (array $row) => ContentType::fromRow($row), $rows);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @inheritDoc */
    public function findCustom(): array
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT * FROM ' . VL_DB_PREFIX . 'content_types' . ' WHERE is_system = FALSE ORDER BY name ASC'
            );

            return array_map(fn (array $row) => ContentType::fromRow($row), $rows);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @inheritDoc */
    public function findActiveCustom(): array
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT * FROM ' . VL_DB_PREFIX . 'content_types' . ' WHERE is_system = FALSE AND is_active = TRUE ORDER BY name ASC'
            );

            return array_map(fn (array $row) => ContentType::fromRow($row), $rows);
        } catch (\Throwable) {
            return [];
        }
    }

    public function save(ContentType $type): ContentType
    {
        $this->bySlug = [];

        $now  = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $data = [
            'name'         => $type->getName(),
            'slug'         => (string) $type->getSlug(),
            'description'  => $type->getDescription(),
            'icon'         => $type->getIcon(),
            'supports'     => json_encode($type->getSupports()),
            'field_schema' => json_encode($type->getFieldSchema()),
            'route_prefix' => $type->getRoutePrefix(),
            'is_system'    => (int) $type->isSystem(),
            'is_active'    => (int) $type->isActive(),
        ];

        if ($type->isNew()) {
            $data['created_at'] = $now;
            $this->db->insert(VL_DB_PREFIX . 'content_types', $data);
            $type->setId((int) $this->db->lastInsertId());
        } else {
            $data['updated_at'] = $now;
            $this->db->update(VL_DB_PREFIX . 'content_types', $data, ['id' => $type->getId()]);
        }

        return $type;
    }

    public function delete(int $id): void
    {
        $this->bySlug = [];

        $this->db->delete(VL_DB_PREFIX . 'content_types', ['id' => $id, 'is_system' => 0]);
    }

    public function renameContentTypeReferences(string $oldSlug, string $newSlug): void
    {
        if ($oldSlug === '' || $newSlug === '' || $oldSlug === $newSlug) {
            return;
        }

        $this->db->transactional(function () use ($oldSlug, $newSlug): void {
            $this->db->update(
                VL_DB_PREFIX . 'categories',
                ['content_type' => $newSlug],
                ['content_type' => $oldSlug],
            );
            $this->db->update(
                VL_DB_PREFIX . 'tags',
                ['content_type' => $newSlug],
                ['content_type' => $oldSlug],
            );
        });
    }

    public function slugExists(string $slug, ?int $excludeId = null): bool
    {
        $sql    = 'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . 'content_types' . ' WHERE slug = ?';
        $params = [$slug];
        $types  = [ParameterType::STRING];

        if ($excludeId !== null) {
            $sql .= ' AND id != ?';
            $params[] = $excludeId;
            $types[]  = ParameterType::INTEGER;
        }

        return (int) $this->db->fetchOne($sql, $params, $types) > 0;
    }
}
