<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Admin\IconHelper;

final class IconHelperAuditTest extends TestCase
{
    public function testRelativeSvgPathIsTreatedAsAPath(): void
    {
        self::assertSame('m10 10h10v10h-10z', IconHelper::resolveIcon('m10 10h10v10h-10z'));
    }

    public function testSvgPathWithSurroundingWhitespaceIsTrimmed(): void
    {
        self::assertSame('M10 10h10v10h-10z', IconHelper::resolveIcon("  M10 10h10v10h-10z  "));
    }
}
