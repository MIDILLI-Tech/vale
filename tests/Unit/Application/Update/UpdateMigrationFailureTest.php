<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Update;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Update\UpdateService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

final class UpdateMigrationFailureTest extends TestCase
{
    public function testAFailedMigrationIsReportedSoThatTheUpdateRollsBack(): void
    {
        $service = new UpdateService(
            $this->createStub(SettingsRepositoryInterface::class),
            sys_get_temp_dir() . '/vl_no_such_installation_' . bin2hex(random_bytes(4)),
            '',
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Migration error');

        $service->runMigrations();
    }
}
