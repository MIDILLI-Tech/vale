<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;

/**
 * Hands a user's posts, revisions and media to somebody else.
 *
 * Their foreign keys cascade, so deleting an author without this step would
 * take published pages and files off the site.
 */
final class UserContentTransfer
{
    private const OWNER_COLUMNS = [
        'posts'     => 'author_id',
        'revisions' => 'author_id',
        'media'     => 'user_id',
    ];

    public function __construct(private readonly Connection $db)
    {
    }

    /** Number of posts and media files the user owns. */
    public function countOwned(int $userId): int
    {
        $total = 0;
        foreach (self::OWNER_COLUMNS as $table => $column) {
            if ($table !== 'revisions') {
                $total += (int) $this->db->fetchOne(
                    'SELECT COUNT(*) FROM ' . VL_DB_PREFIX . $table . ' WHERE ' . $column . ' = ?',
                    [$userId],
                );
            }
        }

        return $total;
    }

    public function transfer(int $fromUserId, int $toUserId): int
    {
        if ($fromUserId === $toUserId) {
            throw new \InvalidArgumentException('Content must move to a different user.');
        }

        $moved = 0;
        foreach (self::OWNER_COLUMNS as $table => $column) {
            $moved += (int) $this->db->update(VL_DB_PREFIX . $table, [$column => $toUserId], [$column => $fromUserId]);
        }

        return $moved;
    }
}
