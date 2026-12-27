<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredApp;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Maintenance\ExportImportService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

final class ExportImportTranslationOrderTest extends TestCase
{
    private Connection $db;
    private ExportImportService $service;

    protected function setUp(): void
    {
        if (!defined('VL_DB_PREFIX')) {
            define('VL_DB_PREFIX', 'vl_');
        }

        $this->db   = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $statements = [
            'CREATE TABLE vl_products (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, language TEXT, name TEXT, translation_of INTEGER NULL, featured_image_id INTEGER NULL, download_file_id INTEGER NULL, description TEXT, short_description TEXT)',
            'CREATE TABLE vl_product_variations (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER, name TEXT, image_id INTEGER NULL, download_file_id INTEGER NULL)',
            'CREATE TABLE vl_product_variation_download_files (id INTEGER PRIMARY KEY AUTOINCREMENT, variation_id INTEGER, media_id INTEGER NOT NULL)',
            'CREATE TABLE vl_product_images (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER, media_id INTEGER NOT NULL)',
            'CREATE TABLE vl_product_download_files (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER, media_id INTEGER NOT NULL)',
            'CREATE TABLE vl_tags (id INTEGER PRIMARY KEY AUTOINCREMENT, content_type TEXT, language TEXT, name TEXT, slug TEXT, translation_of INTEGER NULL)',
            'CREATE TABLE vl_menus (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, name TEXT, language TEXT, translation_of INTEGER NULL)',
            'CREATE TABLE vl_menu_items (id INTEGER PRIMARY KEY AUTOINCREMENT, menu_id INTEGER, parent_id INTEGER NULL, type TEXT, label TEXT, url TEXT NULL, reference_id INTEGER NULL, sort_order INTEGER DEFAULT 0)',
            'CREATE TABLE vl_forms (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, name TEXT, translation_of INTEGER NULL)',
            'CREATE TABLE vl_form_submissions (id INTEGER PRIMARY KEY AUTOINCREMENT, form_id INTEGER)',
        ];
        foreach ($statements as $statement) {
            $this->db->executeStatement($statement);
        }

        $this->service = new ExportImportService($this->db, $this->createStub(SettingsRepositoryInterface::class));
    }

    public function testTranslationLinksAreAppliedRegardlessOfImportOrder(): void
    {
        $result = $this->service->import([
            'data' => [
                'products' => [
                    ['id' => 31, 'slug' => 'tr-product', 'language' => 'tr', 'name' => 'TR', 'translation_of' => 32],
                    ['id' => 32, 'slug' => 'en-product', 'language' => 'en', 'name' => 'EN', 'translation_of' => null],
                ],
                'tags' => [
                    ['id' => 11, 'slug' => 'tr-tag', 'content_type' => 'post', 'language' => 'tr', 'name' => 'TR', 'translation_of' => 22],
                    ['id' => 22, 'slug' => 'en-tag', 'content_type' => 'post', 'language' => 'en', 'name' => 'EN', 'translation_of' => null],
                ],
                'menus' => [
                    ['id' => 41, 'slug' => 'tr-menu', 'name' => 'TR', 'language' => 'tr', 'translation_of' => 42],
                    ['id' => 42, 'slug' => 'en-menu', 'name' => 'EN', 'language' => 'en', 'translation_of' => null],
                ],
                'forms' => [
                    ['id' => 51, 'slug' => 'tr-form', 'name' => 'TR', 'translation_of' => 52],
                    ['id' => 52, 'slug' => 'en-form', 'name' => 'EN', 'translation_of' => null],
                ],
            ],
        ]);

        self::assertTrue($result['success'], (string) json_encode($result['errors']));

        $productOriginal = (int) $this->db->fetchOne("SELECT id FROM vl_products WHERE slug = 'en-product'");
        self::assertSame(
            $productOriginal,
            (int) $this->db->fetchOne("SELECT translation_of FROM vl_products WHERE slug = 'tr-product'"),
        );

        $tagOriginal = (int) $this->db->fetchOne("SELECT id FROM vl_tags WHERE slug = 'en-tag'");
        self::assertSame(
            $tagOriginal,
            (int) $this->db->fetchOne("SELECT translation_of FROM vl_tags WHERE slug = 'tr-tag'"),
        );

        $menuOriginal = (int) $this->db->fetchOne("SELECT id FROM vl_menus WHERE slug = 'en-menu'");
        self::assertSame(
            $menuOriginal,
            (int) $this->db->fetchOne("SELECT translation_of FROM vl_menus WHERE slug = 'tr-menu'"),
        );

        $formOriginal = (int) $this->db->fetchOne("SELECT id FROM vl_forms WHERE slug = 'en-form'");
        self::assertSame(
            $formOriginal,
            (int) $this->db->fetchOne("SELECT translation_of FROM vl_forms WHERE slug = 'tr-form'"),
        );
    }

    public function testUnmappedMediaReferencesAreClearedOrSkippedInsteadOfKeepingOldIds(): void
    {
        $result = $this->service->import([
            'data' => [
                'products' => [[
                    'id'                => 1, 'slug' => 'media-product', 'language' => 'en', 'name' => 'Product',
                    'featured_image_id' => 900, 'download_file_id' => 901,
                    'variations'        => [[
                        'id'             => 10, 'name' => 'Variant', 'image_id' => 902, 'download_file_id' => 903,
                        'download_files' => [['id' => 20, 'media_id' => 904]],
                    ]],
                    'images'         => [['id' => 30, 'media_id' => 905]],
                    'download_files' => [['id' => 40, 'media_id' => 906]],
                ]],
            ],
        ]);

        self::assertTrue($result['success'], (string) json_encode($result['errors']));

        $product = $this->db->fetchAssociative("SELECT id, featured_image_id, download_file_id FROM vl_products WHERE slug = 'media-product'");
        self::assertIsArray($product);
        self::assertNull($product['featured_image_id']);
        self::assertNull($product['download_file_id']);
        $productId = (int) $product['id'];

        $variation = $this->db->fetchAssociative('SELECT id, image_id, download_file_id FROM vl_product_variations WHERE product_id = ?', [$productId]);
        self::assertIsArray($variation);
        self::assertNull($variation['image_id']);
        self::assertNull($variation['download_file_id']);

        self::assertFalse($this->db->fetchOne('SELECT media_id FROM vl_product_variation_download_files WHERE variation_id = ?', [(int) $variation['id']]));
        self::assertFalse($this->db->fetchOne('SELECT media_id FROM vl_product_images WHERE product_id = ?', [$productId]));
        self::assertFalse($this->db->fetchOne('SELECT media_id FROM vl_product_download_files WHERE product_id = ?', [$productId]));
    }
}
