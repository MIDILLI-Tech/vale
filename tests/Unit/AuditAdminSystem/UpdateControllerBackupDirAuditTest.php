<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAdminSystem;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ValeApp\App\Controllers\Admin\UpdateController;

#[CoversNothing]
final class UpdateControllerBackupDirAuditTest extends TestCase
{
    private function isAllowedBackupDir(string $backupDir): bool
    {
        $controller = (new \ReflectionClass(UpdateController::class))->newInstanceWithoutConstructor();
        $method     = new \ReflectionMethod(UpdateController::class, 'isAllowedBackupDir');

        return (bool) $method->invoke($controller, $backupDir);
    }

    public function testBackupsRootItselfIsNotAnAllowedBackupDirectory(): void
    {
        $base = dirname(__DIR__, 3) . '/storage/backups';
        if (!is_dir($base)) {
            mkdir($base, 0777, true);
        }
        $real = realpath($base);
        self::assertNotFalse($real);

        self::assertFalse(
            $this->isAllowedBackupDir($real),
            'The backups root must not be accepted as one backup directory.'
        );
        self::assertFalse($this->isAllowedBackupDir($real . '/'));
    }

    public function testASingleBackupSubdirectoryIsStillAllowed(): void
    {
        $base = dirname(__DIR__, 3) . '/storage/backups';
        if (!is_dir($base)) {
            mkdir($base, 0777, true);
        }
        $sub = $base . '/audit-' . bin2hex(random_bytes(4));
        mkdir($sub);
        try {
            self::assertTrue($this->isAllowedBackupDir($sub));
        } finally {
            @rmdir($sub);
        }
    }
}
