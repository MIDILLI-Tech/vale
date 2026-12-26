<?php

declare(strict_types=1);

namespace ValeApp\Domain\Shop\Port;

interface DownloadClaimInterface
{
    /** Atomically consume one download; false when the limit is already used up. */
    public function claimDownload(int $grantId): bool;
}
