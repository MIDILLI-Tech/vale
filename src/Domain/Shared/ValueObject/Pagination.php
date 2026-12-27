<?php

declare(strict_types=1);

namespace ValeApp\Domain\Shared\ValueObject;

/**
 * Represents pagination and sorting parameters.
 */
final readonly class Pagination
{
    public int $page;
    public int $perPage;
    public int $offset;

    public function __construct(
        int $page = 1,
        int $perPage = 20,
        public ?string $sortBy = null,
        public string $sortDir = 'desc',
    ) {
        $page    = max(1, $page);
        $perPage = max(1, $perPage);

        // (page - 1) * perPage must stay inside PHP_INT_MAX.
        $maxPage = $perPage === 1 ? PHP_INT_MAX : intdiv(PHP_INT_MAX, $perPage) + 1;

        $this->page    = min($page, $maxPage);
        $this->perPage = $perPage;
        $this->offset  = ($this->page - 1) * $perPage;
    }

    public function totalPages(int $totalItems): int
    {
        if ($totalItems <= 0) {
            return 0;
        }

        return intdiv($totalItems - 1, $this->perPage) + 1;
    }

    /**
     * Returns a validated ORDER BY clause. $allowed is a whitelist of column names.
     * Falls back to $default if sortBy is null or not in the whitelist.
     * When $prefix is given, sort columns are prefixed with "$prefix." to avoid
     * ambiguous column errors in joined queries (e.g. "id" -> "s.id").
     * The $default should NOT include the prefix in that case.
     */
    public function orderByClause(array $allowed, string $default = 'id DESC', string $prefix = ''): string
    {
        $sortBy = $this->sortBy;
        if ($prefix !== '') {
            $allowed = array_map(fn (string $col) => $prefix . '.' . $col, $allowed);
            if ($sortBy !== null) {
                $sortBy = $prefix . '.' . $sortBy;
            }
        }
        if ($sortBy === null || !in_array($sortBy, $allowed, true)) {
            $col = $prefix !== '' ? $prefix . '.' . $default : $default;
            return ' ORDER BY ' . $col;
        }
        $dir = strtoupper($this->sortDir) === 'ASC' ? 'ASC' : 'DESC';
        return ' ORDER BY ' . $sortBy . ' ' . $dir;
    }
}
