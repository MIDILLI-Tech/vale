<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Security;

use Doctrine\DBAL\Connection;

/**
 * Looks up API tokens. A token is only as good as its owner: it stops working
 * when the owner is deactivated or may no longer create tokens (settings.edit).
 */
final readonly class ApiTokenGuard
{
    public function __construct(private Connection $db)
    {
    }

    /** @return array{id: int|string, user_id: int|string, abilities: ?string}|null */
    public function find(string $plainToken): ?array
    {
        $p   = VL_DB_PREFIX;
        $row = $this->db->fetchAssociative(
            "SELECT t.id, t.user_id, t.abilities FROM {$p}api_tokens t"
            . " INNER JOIN {$p}users u ON u.id = t.user_id AND u.is_active = TRUE"
            . ' WHERE t.token = ? AND (t.expires_at IS NULL OR t.expires_at > ?)'
            . " AND (EXISTS (SELECT 1 FROM {$p}user_roles sur INNER JOIN {$p}roles sr ON sr.id = sur.role_id"
            . " WHERE sur.user_id = u.id AND sr.slug = 'super_admin')"
            . " OR EXISTS (SELECT 1 FROM {$p}user_roles pur INNER JOIN {$p}role_permissions prp ON prp.role_id = pur.role_id"
            . " INNER JOIN {$p}permissions pp ON pp.id = prp.permission_id"
            . " WHERE pur.user_id = u.id AND pp.slug = 'settings.edit'))",
            [hash('sha256', $plainToken), date('Y-m-d H:i:s')],
        );

        return $row === false ? null : $row;
    }

    /** Whoever recovers an account must not leave a token of the previous holder behind. */
    public static function revokeAll(Connection $db, int $userId): void
    {
        $db->delete(VL_DB_PREFIX . 'api_tokens', ['user_id' => $userId]);
    }
}
