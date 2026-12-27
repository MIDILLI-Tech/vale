<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Media;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Media\MediaOwnerResolver;

final class MediaOwnerResolverAuditTest extends TestCase
{
    public function testResolverSkipsInactiveAdministrators(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE vl_users (id INTEGER PRIMARY KEY AUTOINCREMENT, is_active INTEGER NOT NULL DEFAULT 1)');
        $db->executeStatement('CREATE TABLE vl_roles (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL)');
        $db->executeStatement('CREATE TABLE vl_user_roles (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL)');

        $db->insert('vl_roles', ['slug' => 'super_admin']);
        $superId = (int) $db->lastInsertId();
        $db->insert('vl_roles', ['slug' => 'admin']);
        $adminId = (int) $db->lastInsertId();

        $db->insert('vl_users', ['is_active' => 0]);
        $inactiveId = (int) $db->lastInsertId();
        $db->insert('vl_user_roles', ['user_id' => $inactiveId, 'role_id' => $superId]);

        $db->insert('vl_users', ['is_active' => 1]);
        $activeId = (int) $db->lastInsertId();
        $db->insert('vl_user_roles', ['user_id' => $activeId, 'role_id' => $adminId]);

        $resolver = new MediaOwnerResolver($db);

        self::assertSame($activeId, $resolver->resolve());
    }
}
