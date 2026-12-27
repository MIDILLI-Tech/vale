<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditDeferredApp;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Persistence\DbalCategoryRepository;

final class CategorySlugExistsLanguageTest extends TestCase
{
    public function testSlugExistsIsScopedToLanguage(): void
    {
        if (!defined('VL_DB_PREFIX')) {
            define('VL_DB_PREFIX', 'vl_');
        }

        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement(
            'CREATE TABLE vl_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, content_type TEXT, language TEXT, name TEXT, slug TEXT)'
        );
        $db->insert('vl_categories', ['slug' => 'shared-cat', 'content_type' => 'post', 'language' => 'en', 'name' => 'EN']);
        $db->insert('vl_categories', ['slug' => 'shared-cat', 'content_type' => 'post', 'language' => 'tr', 'name' => 'TR']);
        $englishId = (int) $db->fetchOne("SELECT id FROM vl_categories WHERE language = 'en'");

        $repo = new DbalCategoryRepository($db);

        self::assertTrue($repo->slugExists('shared-cat', null, 'post', 'en'));
        self::assertTrue($repo->slugExists('shared-cat', null, 'post', 'tr'));
        self::assertFalse($repo->slugExists('shared-cat', null, 'post', 'de'));
        self::assertFalse($repo->slugExists('shared-cat', $englishId, 'post', 'en'));
        self::assertTrue($repo->slugExists('shared-cat', $englishId, 'post', 'tr'));
        self::assertTrue($repo->slugExists('shared-cat', null, 'post'));
    }
}
