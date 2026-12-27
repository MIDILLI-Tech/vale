<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Maintenance;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Maintenance\ExportImportService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

final class ExportImportAuditTest extends TestCase
{
    private Connection $db;
    private ExportImportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->createSchema();
        $this->service = new ExportImportService($this->db, $this->createStub(SettingsRepositoryInterface::class));
    }

    private function createSchema(): void
    {
        $sql = [
            'CREATE TABLE vl_roles (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, name TEXT)',
            'CREATE TABLE vl_users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT UNIQUE, name TEXT, password TEXT, is_active INTEGER DEFAULT 1)',
            'CREATE TABLE vl_user_roles (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, role_id INTEGER)',
            'CREATE TABLE vl_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, content_type TEXT, language TEXT, author_id INTEGER, title TEXT, body TEXT NULL)',
            'CREATE TABLE vl_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, entity_type TEXT, entity_id INTEGER, parent_id INTEGER NULL, author_email TEXT, body TEXT, user_id INTEGER NULL)',
            'CREATE TABLE vl_menus (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, name TEXT, language TEXT DEFAULT \'en\', translation_of INTEGER NULL)',
            'CREATE TABLE vl_menu_items (id INTEGER PRIMARY KEY AUTOINCREMENT, menu_id INTEGER, parent_id INTEGER NULL, type TEXT, label TEXT, url TEXT NULL, reference_id INTEGER NULL, sort_order INTEGER DEFAULT 0)',
            'CREATE TABLE vl_product_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, language TEXT, parent_id INTEGER NULL, translation_of INTEGER NULL, name TEXT, image_id INTEGER NULL)',
        ];
        foreach ($sql as $statement) {
            $this->db->executeStatement($statement);
        }
    }

    public function testReimportingAMenuDoesNotDuplicateItsItems(): void
    {
        $data = [
            'data' => [
                'menus' => [[
                    'id'    => 10,
                    'slug'  => 'main',
                    'name'  => 'Main',
                    'items' => [
                        ['id' => 1000, 'type' => 'custom', 'label' => 'Home', 'url' => '/', 'reference_id' => null, 'parent_id' => null, 'sort_order' => 0],
                        ['id' => 1001, 'type' => 'custom', 'label' => 'Shop', 'url' => '/shop', 'reference_id' => null, 'parent_id' => null, 'sort_order' => 1],
                    ],
                ]],
            ],
        ];

        $this->assertTrue($this->service->import($data)['success']);
        $this->assertTrue($this->service->import($data)['success']);

        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM vl_menu_items'));
    }

    public function testCustomPostTypeCommentsAreRemappedToTheImportedPost(): void
    {
        $result = $this->service->import([
            'data' => [
                'users' => [
                    ['id' => 5, 'email' => 'author@example.com', 'name' => 'Author', 'password' => 'h', 'role_slugs' => []],
                ],
                'posts' => [
                    ['id' => 20, 'slug' => 'soup', 'content_type' => 'recipe', 'language' => 'en', 'author_id' => 5, 'title' => 'Soup', 'body' => ''],
                ],
                'comments' => [
                    ['id' => 1, 'entity_type' => 'recipe', 'entity_id' => 20, 'parent_id' => null, 'author_email' => 'a@example.com', 'body' => 'Nice', 'user_id' => null],
                ],
            ],
        ]);

        self::assertTrue($result['success']);
        $postId    = (int) $this->db->fetchOne('SELECT id FROM vl_posts WHERE slug = ?', ['soup']);
        $commentTo = $this->db->fetchOne('SELECT entity_id FROM vl_comments WHERE body = ?', ['Nice']);

        self::assertNotFalse($commentTo);
        self::assertSame($postId, (int) $commentTo);
    }

    public function testPageCommentsStoredAsPostEntityTypeAreNotDropped(): void
    {
        $result = $this->service->import([
            'data' => [
                'users' => [
                    ['id' => 5, 'email' => 'author@example.com', 'name' => 'Author', 'password' => 'h', 'role_slugs' => []],
                ],
                'pages' => [
                    ['id' => 30, 'slug' => 'about', 'content_type' => 'page', 'language' => 'en', 'author_id' => 5, 'title' => 'About', 'body' => ''],
                ],
                'comments' => [
                    ['id' => 1, 'entity_type' => 'post', 'entity_id' => 30, 'parent_id' => null, 'author_email' => 'a@example.com', 'body' => 'Page comment', 'user_id' => null],
                ],
            ],
        ]);

        self::assertTrue($result['success']);
        $pageId    = (int) $this->db->fetchOne('SELECT id FROM vl_posts WHERE slug = ?', ['about']);
        $commentTo = $this->db->fetchOne('SELECT entity_id FROM vl_comments WHERE body = ?', ['Page comment']);

        self::assertNotFalse($commentTo);
        self::assertSame($pageId, (int) $commentTo);
    }

    public function testShopCategoryMenuReferenceIsRemapped(): void
    {
        $result = $this->service->import([
            'data' => [
                'categories' => [
                    'content' => [],
                    'product' => [
                        ['id' => 7, 'slug' => 'shoes', 'language' => 'en', 'name' => 'Shoes', 'parent_id' => null, 'image_id' => null],
                    ],
                ],
                'menus' => [[
                    'id'    => 10,
                    'slug'  => 'main',
                    'name'  => 'Main',
                    'items' => [
                        ['id' => 1000, 'type' => 'shop_category', 'label' => 'Shoes', 'url' => '/shop?category=shoes', 'reference_id' => 7, 'parent_id' => null, 'sort_order' => 0],
                    ],
                ]],
            ],
        ]);

        self::assertTrue($result['success']);
        $categoryId = (int) $this->db->fetchOne('SELECT id FROM vl_product_categories WHERE slug = ?', ['shoes']);
        $reference  = $this->db->fetchOne('SELECT reference_id FROM vl_menu_items WHERE label = ?', ['Shoes']);

        self::assertNotFalse($reference);
        self::assertSame($categoryId, (int) $reference);
    }
}
