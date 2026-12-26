<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Persistence;

/**
 * Builds "contains" patterns for user-supplied search terms.
 *
 * The wildcards % and _ are escaped with "!" because the default escape
 * character differs between MySQL, PostgreSQL and SQLite; every LIKE using
 * such a pattern must carry the ESCAPE clause below.
 */
final class LikePattern
{
    public const ESCAPE = " ESCAPE '!'";

    public static function contains(string $term): string
    {
        return '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }
}
