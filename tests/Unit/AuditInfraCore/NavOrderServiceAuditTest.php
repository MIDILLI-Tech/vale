<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Admin\NavOrderService;

final class NavOrderServiceAuditTest extends TestCase
{
    public function testNonStringSavedIdsAreIgnoredInsteadOfCrashing(): void
    {
        $service = new NavOrderService();

        $ordered = $service->getOrderedGroups((string) json_encode([['nested'], 42, 'dashboard']));

        self::assertSame('dashboard', $ordered[0]['id']);
        self::assertCount(count($service->getDefaultOrder()), $ordered);
    }
}
