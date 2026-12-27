<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\ProductImporter;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Content\SlugService;
use ValeApp\Infrastructure\Media\ImageProcessor;

final class ProductImporterAuditTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];
    }

    private function tempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'audit_import_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function importer(Connection $db, SlugService $slug): ProductImporter
    {
        return new ProductImporter($db, $slug, new ImageProcessor(), []);
    }

    private function slugStub(string $value = 'imported'): SlugService
    {
        $slug = $this->createStub(SlugService::class);
        $slug->method('generate')->willReturn(new Slug($value));
        $slug->method('unique')->willReturn(new Slug($value));

        return $slug;
    }

    public function testDelimiterSniffIgnoresQuotedCommas(): void
    {
        $csv = "Handle;Title;Body (HTML)\n"
            . "semi-product;\"Semi Product\";\"a, b, c, d, e, f\"\n";

        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(false);
        $db->method('insert')->willReturn(1);
        $db->method('lastInsertId')->willReturn('500');

        $result = $this->importer($db, $this->slugStub('semi-product'))->importShopify($this->tempFile($csv), false);

        self::assertTrue($result['success']);
        self::assertSame(1, $result['imported']);
    }

    public function testXlsxRelationshipTargetWithLeadingSlashIsFound(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'audit_xlsx_');
        self::assertNotFalse($path);
        $this->tempFiles[] = $path;

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?>'
            . '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Products" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="/xl/worksheets/products.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/worksheets/products.xml', '<?xml version="1.0"?><worksheet><sheetData>'
            . '<row r="1">'
            . '<c r="A1" t="inlineStr"><is><t>Handle</t></is></c>'
            . '<c r="B1" t="inlineStr"><is><t>Title</t></is></c>'
            . '<c r="C1" t="inlineStr"><is><t>Status</t></is></c>'
            . '</row>'
            . '<row r="2">'
            . '<c r="A2" t="inlineStr"><is><t>xlsx-prod</t></is></c>'
            . '<c r="B2" t="inlineStr"><is><t>Xlsx Product</t></is></c>'
            . '<c r="C2" t="inlineStr"><is><t>active</t></is></c>'
            . '</row>'
            . '</sheetData></worksheet>');
        $zip->close();

        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(false);
        $db->method('insert')->willReturn(1);
        $db->method('lastInsertId')->willReturn('700');
        $db->method('update')->willReturn(1);

        $result = $this->importer($db, $this->slugStub('xlsx-prod'))->importShopify($path, false);

        self::assertTrue($result['success']);
        self::assertSame(1, $result['imported']);
    }

    public function testEbayReimportSkipsAnExistingProduct(): void
    {
        $csv = "Item number,Title,Available quantity,Start price,Custom label (SKU)\n"
            . "\"12345\",\"Item A\",\"5\",9.99,EBAY-1\n";

        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(42);
        $db->method('insert')->willReturn(1);
        $db->method('lastInsertId')->willReturn('900');
        $db->method('update')->willReturn(1);

        $result = $this->importer($db, $this->slugStub('item-a'))->importEbay($this->tempFile($csv), false);

        self::assertSame(0, $result['imported']);
        self::assertSame(1, $result['skipped']);
    }

    public function testEbayRelationshipColumnsBuildVariations(): void
    {
        $csv = "Item number,Title,Relationship,RelationshipDetails,Custom label (SKU),Available quantity,Start price\n"
            . "\"12345\",Shirt,,Size=S;M,,,\n"
            . "\"12345\",,Variation,Size=S,SHIRT-S,5,10.00\n"
            . "\"12345\",,Variation,Size=M,SHIRT-M,3,11.00\n";

        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(false);
        $db->method('lastInsertId')->willReturn('300');
        $db->method('update')->willReturn(1);

        $insertedVariations = [];
        $db->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$insertedVariations): int {
            if ($table === VL_DB_PREFIX . 'product_variations') {
                $insertedVariations[] = $data;
            }

            return 1;
        });

        $result = $this->importer($db, $this->slugStub('shirt'))->importEbay($this->tempFile($csv), false);

        self::assertSame(1, $result['imported']);
        self::assertSame(2, $result['variants']);
        self::assertCount(2, $insertedVariations);
    }

    public function testUpdatingBySkuWithEmptySlugKeepsANameBasedSlug(): void
    {
        $csv = "Name,Slug,SKU,Price\n"
            . "Updated,,UP-001,15.00\n";

        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(42);
        $db->method('update')->willReturn(1);

        $captured = null;
        $slug     = $this->createStub(SlugService::class);
        $slug->method('unique')->willReturnCallback(static function (string $text) use (&$captured): Slug {
            $captured = $text;

            return new Slug('updated');
        });

        $result = $this->importer($db, $slug)->importProducts($this->tempFile($csv), false, false, true);

        self::assertTrue($result['success']);
        self::assertSame('Updated', $captured);
    }

    public function testEmptyLanguageColumnFallsBackToEnglish(): void
    {
        $csv = "Name,Language,SKU,Price\n"
            . "Widget,,W-1,9.99\n";

        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(false);
        $db->method('lastInsertId')->willReturn('500');
        $db->method('delete')->willReturn(0);
        $db->method('insert')->willReturn(1);

        $inserted = null;
        $db->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$inserted): int {
            if ($table === VL_DB_PREFIX . 'products') {
                $inserted = $data;
            }

            return 1;
        });

        $result = $this->importer($db, $this->slugStub('widget'))->importProducts($this->tempFile($csv), false);

        self::assertTrue($result['success']);
        self::assertIsArray($inserted);
        self::assertSame('en', $inserted['language']);
    }

    public function testUpdateSlugUniquenessIsScopedToTheProductsLanguage(): void
    {
        $csv = "Name,Slug,Language,SKU,Price\n"
            . "Schuh,schuh,de,DE-1,15.00\n";

        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(42);
        $db->method('update')->willReturn(1);

        $captured = null;
        $slug     = $this->createStub(SlugService::class);
        $slug->method('unique')->willReturnCallback(static function (
            string $text,
            string $table,
            string $column = 'slug',
            ?int $excludeId = null,
            ?string $extraWhere = null,
            array $extraParams = [],
        ) use (&$captured): Slug {
            $captured = [$text, $extraWhere, $extraParams];

            return new Slug('schuh');
        });

        $result = $this->importer($db, $slug)->importProducts($this->tempFile($csv), false, false, true);

        self::assertTrue($result['success']);
        self::assertSame(['schuh', 'language = ?', ['de']], $captured);
    }
}
