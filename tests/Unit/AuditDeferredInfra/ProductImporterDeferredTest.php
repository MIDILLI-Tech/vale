<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredInfra;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Shop\ProductImporter;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Content\SlugService;
use ValeApp\Infrastructure\Media\ImageProcessor;

final class ProductImporterDeferredTest extends TestCase
{
    public function testUpdateExistingProductUpdatesVariationsFromJson(): void
    {
        $varsJson   = '[{"sku":"VPRO-S","price":24.99,"stock_quantity":5},{"sku":"VPRO-L","price":34.99,"stock_quantity":3}]';
        $csvContent = "Name,Slug,SKU,Price,Stock Quantity,Status,Type,Variations\n"
            . 'Var Product,var-prod,VPRO-001,29.99,10,published,variable,"'
            . str_replace('"', '""', $varsJson) . '"' . "\n";
        $filePath = $this->createTempFile($csvContent);

        $db          = $this->createStub(Connection::class);
        $slugService = $this->createStub(SlugService::class);
        $slugService->method('unique')->willReturn(new Slug('var-prod'));

        $updatedVariations  = [];
        $insertedVariations = [];
        $deletedVariations  = [];

        $db->method('fetchOne')->willReturn(42);
        $db->method('fetchAllAssociative')->willReturn([
            ['id' => 901, 'sku' => 'VPRO-S'],
            ['id' => 900, 'sku' => 'OLD-S'],
        ]);
        $db->method('update')->willReturnCallback(
            static function (string $table, array $data, array $criteria) use (&$updatedVariations): int {
                if ($table === 'vl_product_variations') {
                    $updatedVariations[] = ['data' => $data, 'criteria' => $criteria];
                }
                return 1;
            },
        );
        $db->method('insert')->willReturnCallback(
            static function (string $table, array $data) use (&$insertedVariations): int {
                if ($table === 'vl_product_variations') {
                    $insertedVariations[] = $data;
                }
                return 1;
            },
        );
        $db->method('delete')->willReturnCallback(
            static function (string $table, array $criteria) use (&$deletedVariations): int {
                if ($table === 'vl_product_variations') {
                    $deletedVariations[] = $criteria;
                }
                return 1;
            },
        );
        $db->method('lastInsertId')->willReturn('902');

        $importer = new ProductImporter(
            $db,
            $slugService,
            new ImageProcessor(),
            ['thumbnails' => ['sizes' => []]],
        );

        $res = $importer->importProducts($filePath, false, false, true);
        unlink($filePath);

        self::assertTrue($res['success']);
        self::assertSame(1, $res['imported']);
        self::assertSame(2, $res['variants']);

        self::assertCount(1, $updatedVariations);
        self::assertSame('VPRO-S', $updatedVariations[0]['data']['sku']);
        self::assertEquals(24.99, $updatedVariations[0]['data']['price']);
        self::assertSame(5, $updatedVariations[0]['data']['stock_quantity']);
        self::assertSame(['id' => 901], $updatedVariations[0]['criteria']);

        self::assertCount(1, $insertedVariations);
        self::assertSame('VPRO-L', $insertedVariations[0]['sku']);
        self::assertEquals(34.99, $insertedVariations[0]['price']);

        self::assertSame([['id' => 900]], $deletedVariations);
    }

    public function testPrivateImageUrlsAreRejectedBySafetyGuard(): void
    {
        $db          = $this->createStub(Connection::class);
        $slugService = $this->createStub(SlugService::class);
        $importer    = new ProductImporter(
            $db,
            $slugService,
            new ImageProcessor(),
            ['thumbnails' => ['sizes' => []]],
        );

        $method = new \ReflectionMethod(ProductImporter::class, 'isSafeUrl');

        self::assertFalse($method->invoke($importer, 'http://127.0.0.1/image.jpg'));
        self::assertFalse($method->invoke($importer, 'http://169.254.169.254/latest/meta-data/'));
        self::assertFalse($method->invoke($importer, 'file:///etc/passwd'));
        self::assertTrue($method->invoke($importer, 'https://93.184.216.34/image.jpg'));
    }

    private function createTempFile(string $content): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'import_test');
        file_put_contents($temp, $content);

        return $temp;
    }
}
