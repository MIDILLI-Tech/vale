<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredCheckout;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\RequestFactory;
use Slim\Psr7\Factory\ResponseFactory;
use ValeApp\App\Controllers\Api\ProductApiController;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\ProductCategoryRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Content\SlugService;
use ValeApp\Infrastructure\Media\MediaUploadService;
use ValeApp\Infrastructure\Media\RemoteImageImporter;

final class ProductApiVariationMediaTest extends TestCase
{
    private function controller(
        ProductRepositoryInterface $products,
        MediaRepositoryInterface $mediaRepo,
    ): ProductApiController {
        $mediaService = $this->createStub(MediaUploadService::class);
        $slugService  = $this->createStub(SlugService::class);
        $slugService->method('unique')->willReturn(new Slug('api-product'));

        return new ProductApiController(
            $products,
            $this->createStub(ProductCategoryRepositoryInterface::class),
            $mediaRepo,
            new RemoteImageImporter($mediaRepo, $mediaService),
            $slugService,
            $this->createStub(EventDispatcherInterface::class),
        );
    }

    public function testStoreDoesNotPersistProductWhenVariationImageIsInvalid(): void
    {
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::never())->method('save');

        $mediaRepo = $this->createStub(MediaRepositoryInterface::class);
        $mediaRepo->method('findById')->willReturn(null);

        $controller = $this->controller($products, $mediaRepo);

        $request = (new RequestFactory())->createRequest('POST', '/api/v1/products')
            ->withParsedBody([
                'name'       => 'Variable Product',
                'price'      => 10,
                'variations' => [[
                    'sku'   => 'VAR-BAD-IMAGE',
                    'price' => 5,
                    'image' => '999',
                ]],
            ])
            ->withAttribute('api_user_id', 1);

        $response = $controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(422, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        self::assertStringContainsString('variation "image"', (string) ($payload['error'] ?? ''));
    }

    public function testUpdateDoesNotPersistProductWhenVariationDownloadFileIsInvalid(): void
    {
        $product = new Product('Original Name', new Slug('original-name'));
        $product->setId(123);

        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::never())->method('save');
        $products->method('findById')->with(123)->willReturn($product);

        $mediaRepo = $this->createStub(MediaRepositoryInterface::class);
        $mediaRepo->method('findById')->willReturn(null);

        $controller = $this->controller($products, $mediaRepo);

        $request = (new RequestFactory())->createRequest('PUT', '/api/v1/products/123')
            ->withParsedBody([
                'name'       => 'Changed Name',
                'variations' => [[
                    'sku'            => 'VAR-BAD-FILE',
                    'price'          => 5,
                    'download_files' => ['999'],
                ]],
            ])
            ->withAttribute('api_user_id', 1);

        $response = $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => '123']);

        self::assertSame(422, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        self::assertStringContainsString('variation "download_files"', (string) ($payload['error'] ?? ''));
    }
}
