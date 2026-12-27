<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Admin;

use ValeApp\Domain\Content\Entity\Post;

/**
 * The form keeps the status "draft" and sends a date instead, or names an entry
 * that takes over later. Cron publishes both, so both need the publish permission.
 */
trait SchedulesPublicationTrait
{
    /** @param array<string, mixed> $body */
    private function schedulesPublication(array $body, ?Post $existing = null): bool
    {
        if (empty($body['set_schedule'])) {
            return false;
        }

        $swapId = is_scalar($body['swap_post_id'] ?? null) ? (int) $body['swap_post_id'] : 0;
        if ($swapId > 0 && $swapId !== $existing?->getSwapPostId()) {
            return true;
        }

        $date = is_string($body['published_at'] ?? null) ? trim($body['published_at']) : '';
        if ($date === '') {
            return false;
        }

        // Saving an entry somebody else scheduled keeps its date.
        $isPlanned = $existing !== null && ($existing->getStatus() === 'scheduled' || $existing->isPublishScheduled());

        return !$isPlanned || $existing->getPublishedAt()?->format('Y-m-d\TH:i') !== $date;
    }
}
