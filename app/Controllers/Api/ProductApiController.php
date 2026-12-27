<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Exception\DomainException;
use ValeApp\Domain\Shared\Exception\ValidationException;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Entity\ProductCategory;
use ValeApp\Domain\Shop\Repository\ProductCategoryRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Content\SlugService;
use ValeApp\Infrastructure\Media\RemoteImageImporter;

final class ProductApiController
{
    /** Statuses accepted by the ?status= listing filter. */
    private const STATUSES = ['draft', 'published', 'unlisted', 'scheduled', 'archived', 'trash'];

    private const WRITE_ABILITY = 'write:products';

    private const MAX_PAGE = 1_000_000;

    /** Payload fields stored as text; JSON clients also send them as numbers. */
    private const STRING_FIELDS = [
        'name', 'slug', 'sku', 'description', 'short_description', 'status', 'type', 'shipping_class',
        'gtin', 'mpn', 'brand', 'google_product_category', 'condition', 'gender', 'age_group', 'color',
        'size', 'material', 'pattern', 'custom_label_0', 'custom_label_1', 'custom_label_2',
        'custom_label_3', 'custom_label_4', 'comment_status', 'vote_status', 'vat_mode', 'refund_mode',
        'meta_title', 'meta_description', 'download_source', 'download_url', 'manual_url', 'download_mode',
    ];

    private const ENUM_FIELDS = [
        'status'         => self::STATUSES,
        'type'           => ['simple', 'variable', 'digital'],
        'shipping_class' => ['use_global', 'free', 'digital', 'custom', 'do_not_ship'],
        'vat_mode'       => ['use_global', 'custom'],
    ];

    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly ProductCategoryRepositoryInterface $categories,
        private readonly MediaRepositoryInterface $mediaRepo,
        private readonly RemoteImageImporter $imageImporter,
        private readonly SlugService $slugService,
        private readonly EventDispatcherInterface $events,
    ) {
    }

    /** GET /api/v1/products */
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $params  = $request->getQueryParams();
        $page    = min(self::MAX_PAGE, max(1, (int) ($params['page'] ?? 1)));
        $perPage = min(100, max(1, (int) ($params['per_page'] ?? 15)));

        try {
            $status = ApiStatusFilter::parse($params['status'] ?? null, self::STATUSES);
        } catch (ValidationException $e) {
            return $this->json($response->withStatus(422), [
                'error'  => 'Validation failed',
                'errors' => $e->getErrors(),
            ]);
        }

        $abilities = (string) $request->getAttribute('api_abilities', '');
        if (ApiStatusFilter::needsWriteAccess($status)
            && !ApiStatusFilter::tokenHasAbility($abilities, self::WRITE_ABILITY)) {
            return $this->json($response->withStatus(403), [
                'error'   => 'Forbidden',
                'message' => 'Listing unpublished content requires the ' . self::WRITE_ABILITY . ' ability.',
            ]);
        }

        $filters = [];
        if ($status !== null) {
            $filters['status'] = $status;
        }

        foreach (['sku', 'search', 'type'] as $key) {
            if (isset($params[$key]) && trim((string) $params[$key]) !== '') {
                $filters[$key] = trim((string) $params[$key]);
            }
        }
        if (isset($params['on_sale']) && in_array(strtolower((string) $params['on_sale']), ['1', 'true', 'yes'], true)) {
            $filters['on_sale'] = true;
        }

        $products = $this->products->findAll(new Pagination($page, $perPage), $filters);
        $total    = $this->products->count($filters);

        return $this->json($response, [
        'data' => array_map(fn (Product $p) => $this->serialize($p, $this->canWrite($request)), $products),
        'meta' => [
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => (int) ceil($total / $perPage),
            'status'      => $status ?? 'all',
        ],
        ]);
    }

    /** GET /api/v1/products/{slug} */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $slug = new Slug($args['slug']);
        } catch (DomainException) {
            return $this->error($response, 404, 'Not Found');
        }

        $product = $this->products->findBySlug($slug);
        if ($product === null || !$this->mayRead($request, $product)) {
            return $this->error($response, 404, 'Not Found');
        }

        return $this->json($response, ['data' => $this->serialize($product, $this->canWrite($request))]);
    }

    /** GET /api/v1/products/id/{id} */
    public function showById(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $product = $this->products->findById((int) ($args['id'] ?? 0));
        if ($product === null || !$this->mayRead($request, $product)) {
            return $this->error($response, 404, 'Not Found');
        }

        return $this->json($response, ['data' => $this->serialize($product, $this->canWrite($request))]);
    }

    private function canWrite(ServerRequestInterface $request): bool
    {
        return ApiStatusFilter::tokenHasAbility($request->getAttribute('api_abilities', ''), self::WRITE_ABILITY);
    }

    /** Same rule as the list endpoint: unpublished products need the write ability. */
    private function mayRead(ServerRequestInterface $request, Product $product): bool
    {
        return ApiStatusFilter::isPubliclyReadable($product->getStatus()) || $this->canWrite($request);
    }

    /** POST /api/v1/products */
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $data   = (array) $request->getParsedBody();
        $userId = (int) $request->getAttribute('api_user_id');

        try {
            $data = self::normalizeStrings($data);
        } catch (DomainException $e) {
            return $this->error($response, 422, $e->getMessage());
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            return $this->error($response, 422, 'Product name is required.');
        }

        if (!empty($data['sku']) && $this->products->findBySku((string) $data['sku']) !== null) {
            return $this->error($response, 422, "SKU '{$data['sku']}' is already in use.");
        }

        try {
            $slug = $this->slugService->unique($data['slug'] ?? $name, VL_DB_PREFIX . 'products');

            $product = new Product($name, $slug);
            $this->applyData($product, $data, $userId);
            $downloadFileIds = $this->importDownloadFiles($data, $userId);
            $variationMedia  = [];
            if (isset($data['variations']) && is_array($data['variations'])) {
                self::validateVariationsBeforeSave($data['variations']);
                $variationMedia = $this->resolveVariationMedia($data['variations'], $userId);
            }
            $galleryIds = isset($data['gallery']) && is_array($data['gallery'])
                ? $this->resolveGalleryIds($data['gallery'], $userId)
                : null;

            $this->products->save($product);
            if ($downloadFileIds !== null) {
                $this->products->saveDownloadFileIds((int) $product->getId(), $downloadFileIds);
            }

            if ($galleryIds !== null) {
                $this->products->saveGalleryImages((int) $product->getId(), $galleryIds);
            }

            if (!empty($data['variations']) && is_array($data['variations'])) {
                $this->saveVariations($product, $data['variations'], $variationMedia);
            }
        } catch (DomainException $e) {
            return $this->error($response, 422, $e->getMessage());
        }

        // Re-fetch so persisted timestamps and relations are reflected
        $fresh = $this->products->findById((int) $product->getId());
        $final = $fresh ?? $product;

        $this->events->doAction('product.created', $final);

        return $this->json($response->withStatus(201), [
        'message' => 'Product created',
        'data'    => $this->serialize($final),
        ]);
    }

    /** PUT /api/v1/products/{id} */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id      = (int) $args['id'];
        $product = $this->products->findById($id);
        if (!$product) {
            return $this->error($response, 404, 'Product not found.');
        }

        $data   = (array) $request->getParsedBody();
        $userId = (int) $request->getAttribute('api_user_id');

        try {
            $data = self::normalizeStrings($data);

            if (isset($data['name'])) {
                $name = trim((string) $data['name']);
                if ($name === '') {
                    return $this->error($response, 422, 'Product name is required.');
                }
                $product->setName($name);
            }

            if (isset($data['slug'])) {
                $newSlug = $this->slugService->unique(
                    $data['slug'],
                    VL_DB_PREFIX . 'products',
                    'slug',
                    $id
                );
                $product->setSlug($newSlug);
            }
        } catch (DomainException $e) {
            return $this->error($response, 422, $e->getMessage());
        }

        if (isset($data['sku'])) {
            $trimmedSku = trim((string) $data['sku']);
            if ($trimmedSku !== '') {
                $conflict = $this->products->findBySku($trimmedSku);
                if ($conflict !== null && $conflict->getId() !== $id) {
                    return $this->error($response, 422, "SKU '{$trimmedSku}' is already in use.");
                }
            }
        }

        try {
            $this->applyData($product, $data, $userId);
            $downloadFileIds = $this->importDownloadFiles($data, $userId);
            $variationMedia  = [];
            if (isset($data['variations']) && is_array($data['variations'])) {
                self::validateVariationsBeforeSave($data['variations']);
                $variationMedia = $this->resolveVariationMedia($data['variations'], $userId);
            }
            $galleryIds = isset($data['gallery']) && is_array($data['gallery'])
                ? $this->resolveGalleryIds($data['gallery'], $userId)
                : null;

            $this->products->save($product);
            if ($downloadFileIds !== null) {
                $this->products->saveDownloadFileIds($id, $downloadFileIds);
            }

            if ($galleryIds !== null) {
                $this->products->saveGalleryImages($id, $galleryIds);
            }

            if (isset($data['variations']) && is_array($data['variations'])) {
                $this->saveVariations($product, $data['variations'], $variationMedia);
            }
        } catch (DomainException $e) {
            return $this->error($response, 422, $e->getMessage());
        }

        // Re-fetch so persisted timestamps and relations are reflected
        $fresh = $this->products->findById($id);
        $final = $fresh ?? $product;

        $this->events->doAction('product.updated', $final);

        return $this->json($response, [
        'message' => 'Product updated',
        'data'    => $this->serialize($final),
        ]);
    }

    /** DELETE /api/v1/products/{id} */
    public function destroy(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $id      = (int) $args['id'];
        $product = $this->products->findById($id);
        if (!$product) {
            return $this->error($response, 404, 'Product not found.');
        }

        $payload = [
            'id'   => $id,
            'sku'  => $product->getSku(),
            'slug' => (string) $product->getSlug(),
        ];
        $this->products->delete($id);
        $this->events->doAction('product.deleted', $payload);

        return $this->json($response, ['message' => 'Product deleted']);
    }

    /** POST /api/v1/products/categories */
    public function storeCategory(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $data = (array) $request->getParsedBody();
        $name = isset($data['name']) && is_scalar($data['name']) ? trim((string) $data['name']) : '';

        if ($name === '') {
            return $this->error($response, 422, 'Category name is required.');
        }

        $explicitSlug = isset($data['slug']) && trim((string) $data['slug']) !== '' ? (string) $data['slug'] : null;

        if ($explicitSlug !== null) {
            try {
                $slug = new Slug($explicitSlug);
            } catch (DomainException) {
                return $this->error($response, 422, 'Invalid category slug.');
            }
        } else {
            $slug = $this->slugService->unique($name, VL_DB_PREFIX . 'product_categories');
        }

        $existing = $this->categories->findBySlug($slug);
        if ($existing !== null) {
            return $this->json($response, [
                'message' => 'Category already exists',
                'data'    => $this->serializeCategory($existing),
            ]);
        }

        $parentId = null;
        if (!empty($data['parent_id'])) {
            $parentId = (int) $data['parent_id'];
            if ($parentId <= 0 || $this->categories->findById($parentId) === null) {
                return $this->error($response, 422, 'Parent category not found.');
            }
        }

        $category = new ProductCategory($name, $slug);
        if (!empty($data['description'])) {
            $category->setDescription((string) $data['description']);
        }
        if ($parentId !== null) {
            $category->setParentId($parentId);
        }

        $saved = $this->categories->save($category);

        return $this->json($response->withStatus(201), [
            'message' => 'Category created',
            'data'    => $this->serializeCategory($saved),
        ]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function serializeCategory(ProductCategory $c): array
    {
        return [
            'id'          => $c->getId(),
            'name'        => $c->getName(),
            'slug'        => (string) $c->getSlug(),
            'parent_id'   => $c->getParentId(),
            'description' => $c->getDescription(),
        ];
    }

    private function applyData(Product $p, array $data, int $userId): void
    {
        if (isset($data['sku'])) {
            $p->setSku($data['sku']);
        }
        if (isset($data['description'])) {
            $p->setDescription($data['description']);
        }
        if (isset($data['short_description'])) {
            $p->setShortDescription($data['short_description']);
        }
        if (isset($data['price'])) {
            $p->setPrice(self::parseNonNegativeFloat($data['price'], 'price'));
        }
        if (array_key_exists('sale_price', $data)) {
            $saleRaw   = $data['sale_price'];
            $salePrice = $saleRaw !== null && (!is_scalar($saleRaw) || trim((string) $saleRaw) !== '')
                ? self::parseNonNegativeFloat($saleRaw, 'sale_price') : null;
            $p->setSalePrice($salePrice);
        }
        if (array_key_exists('sale_price_start', $data)) {
            $p->setSalePriceStart(self::parseSaleDate($data['sale_price_start'], 'sale_price_start'));
        }
        if (array_key_exists('sale_price_end', $data)) {
            $p->setSalePriceEnd(self::parseSaleDate($data['sale_price_end'], 'sale_price_end'));
        }
        if (array_key_exists('upsell_ids', $data)) {
            $p->setUpsellIds(self::normalizeIdList($data['upsell_ids'], 'upsell_ids'));
        }
        if (array_key_exists('cross_sell_ids', $data)) {
            $p->setCrossSellIds(self::normalizeIdList($data['cross_sell_ids'], 'cross_sell_ids'));
        }
        if (isset($data['stock_quantity'])) {
            $p->setStockQuantity((int) $data['stock_quantity']);
        }
        if (isset($data['stock_status'])) {
            $p->setStockStatus(self::normalizeStockStatus((string) $data['stock_status']));
        }
        if (isset($data['status'])) {
            $p->setStatus($data['status']);
        }
        if (isset($data['type'])) {
            $p->setType($data['type']);
        }
        if (isset($data['weight'])) {
            $p->setWeight($data['weight'] !== null ? (float) str_replace(',', '.', (string) $data['weight']) : null);
        }
        if (isset($data['dimensions'])) {
            $p->setDimensions(self::normalizeDimensions($data['dimensions']));
        }
        if (array_key_exists('min_age', $data)) {
            $minAge = (int) $data['min_age'];
            $p->setMinAge($minAge >= 1 && $minAge <= 99 ? $minAge : null);
        }
        if (array_key_exists('batch_number', $data)) {
            $p->setBatchNumber(trim((string) $data['batch_number']) ?: null);
        }

        // Compliance: unit price basis and GPSR contact details.
        $allowedUnits = ['piece', 'g', 'kg', 'oz', 'lb', 'ml', 'l', 'fl_oz', 'gal', 'm', 'm2', 'ft', 'ft2'];
        if (array_key_exists('unit', $data)) {
            $unit = (string) $data['unit'];
            $p->setUnit(in_array($unit, $allowedUnits, true) ? $unit : null);
        }
        if (array_key_exists('base_amount', $data)) {
            $baseAmount = trim((string) $data['base_amount']);
            $p->setBaseAmount($baseAmount !== '' ? max(0.0, (float) str_replace(',', '.', $baseAmount)) : null);
        }
        if (array_key_exists('manufacturer_name', $data)) {
            $p->setManufacturerName(trim((string) $data['manufacturer_name']) ?: null);
        }
        if (array_key_exists('manufacturer_address', $data)) {
            $p->setManufacturerAddress(trim((string) $data['manufacturer_address']) ?: null);
        }
        if (array_key_exists('eu_responsible_name', $data)) {
            $p->setEuResponsibleName(trim((string) $data['eu_responsible_name']) ?: null);
        }
        if (array_key_exists('eu_responsible_address', $data)) {
            $p->setEuResponsibleAddress(trim((string) $data['eu_responsible_address']) ?: null);
        }
        if (array_key_exists('country_of_origin', $data)) {
            $origin = strtoupper(trim((string) $data['country_of_origin']));
            $p->setCountryOfOrigin(preg_match('/^[A-Z]{2}$/', $origin) === 1 ? $origin : null);
        }
        if (array_key_exists('safety_warnings', $data)) {
            $p->setSafetyWarnings(trim((string) $data['safety_warnings']) ?: null);
        }
        if (array_key_exists('warranty_months', $data)) {
            $p->setWarrantyMonths($this->normalizeWarrantyMonths($data['warranty_months']));
        }
        if (array_key_exists('manual_url', $data)) {
            $p->setManualUrl(trim((string) $data['manual_url']) ?: null);
        }
        if (array_key_exists('manual_label', $data)) {
            $p->setManualLabel(trim((string) $data['manual_label']) ?: null);
        }
        if (array_key_exists('digital_waiver', $data)) {
            $p->setDigitalWaiver((bool) $data['digital_waiver']);
        }
        if (isset($data['shipping_class'])) {
            $p->setShippingClass($data['shipping_class']);
        }
        if (isset($data['shipping_cost'])) {
            $cost = $data['shipping_cost'] !== null
                ? self::parseNonNegativeFloat($data['shipping_cost'], 'shipping_cost') : null;
            $p->setShippingCost($cost);
        }

        // GMC
        if (isset($data['gtin'])) {
            $p->setGtin($data['gtin']);
        }
        if (isset($data['mpn'])) {
            $p->setMpn($data['mpn']);
        }
        if (isset($data['brand'])) {
            $p->setBrand($data['brand']);
        }
        if (isset($data['google_product_category'])) {
            $p->setGoogleProductCategory($data['google_product_category']);
        }
        if (isset($data['condition'])) {
            $p->setCondition($data['condition']);
        }
        if (isset($data['gender'])) {
            $p->setGender($data['gender']);
        }
        if (isset($data['age_group'])) {
            $p->setAgeGroup($data['age_group']);
        }
        if (isset($data['color'])) {
            $p->setColor($data['color']);
        }
        if (isset($data['size'])) {
            $p->setSize($data['size']);
        }
        if (isset($data['material'])) {
            $p->setMaterial($data['material']);
        }
        if (isset($data['pattern'])) {
            $p->setPattern($data['pattern']);
        }
        if (isset($data['custom_label_0'])) {
            $p->setCustomLabel0($data['custom_label_0']);
        }
        if (isset($data['custom_label_1'])) {
            $p->setCustomLabel1($data['custom_label_1']);
        }
        if (isset($data['custom_label_2'])) {
            $p->setCustomLabel2($data['custom_label_2']);
        }
        if (isset($data['custom_label_3'])) {
            $p->setCustomLabel3($data['custom_label_3']);
        }
        if (isset($data['custom_label_4'])) {
            $p->setCustomLabel4($data['custom_label_4']);
        }
        if (isset($data['gmc_exclude'])) {
            $p->setGmcExclude((bool) $data['gmc_exclude']);
        }

        // Other
        if (isset($data['comment_status'])) {
            $p->setCommentStatus($data['comment_status']);
        }
        if (isset($data['vote_status'])) {
            $p->setVoteStatus($data['vote_status']);
        }
        if (isset($data['vat_mode'])) {
            $p->setVatMode($data['vat_mode']);
        }
        if (isset($data['refund_mode'])) {
            $allowed = ['use_global', 'allow', 'non_refundable'];
            $p->setRefundMode(in_array($data['refund_mode'], $allowed, true) ? $data['refund_mode'] : 'use_global');
        }
        if (isset($data['vat_rate'])) {
            $p->setVatRate($data['vat_rate'] !== null ? (float) str_replace(',', '.', (string) $data['vat_rate']) : null);
        }
        if (isset($data['meta_title'])) {
            $p->setMetaTitle($data['meta_title']);
        }
        if (isset($data['meta_description'])) {
            $p->setMetaDescription($data['meta_description']);
        }
        if (isset($data['total_sold'])) {
            $p->setTotalSold((int) $data['total_sold']);
        }
        if (isset($data['shipping_country_overrides'])) {
            $p->setShippingCountryOverrides((array) $data['shipping_country_overrides']);
        }
        if (isset($data['vat_country_overrides'])) {
            $p->setVatCountryOverrides((array) $data['vat_country_overrides']);
        }

        // Categories
        if (isset($data['categories']) && is_array($data['categories'])) {
            $p->setCategoryIds($this->resolveCategoryIds($data['categories']));
        }

        // Images — a provided but unimportable value is a 422, never a silent drop.
        if (isset($data['featured_image'])) {
            $raw = trim((string) $data['featured_image']);
            if ($raw !== '') {
                $id = $this->importImage($raw, $userId);
                if ($id === null) {
                    throw new DomainException('Could not import "featured_image". Use a media ID, an absolute https:// URL, or base64 image data.');
                }
                $p->setFeaturedImageId($id);
            } else {
                $p->setFeaturedImageId(null);
            }
        }

        // Digital
        if (isset($data['download_source'])) {
            $p->setDownloadSource($data['download_source']);
        }
        if (isset($data['download_url'])) {
            $p->setDownloadUrl($data['download_url']);
        }
        if (isset($data['download_limit'])) {
            $p->setDownloadLimit((int) $data['download_limit']);
        }
        if (isset($data['download_expiry_days'])) {
            $p->setDownloadExpiryDays((int) $data['download_expiry_days']);
        }
    }

    /**
     * Resolves "download_files" to media IDs. Stored by the caller after the
     * product was saved: a new product has no id before that.
     *
     * @param array<string, mixed> $data
     * @return int[]|null null when the payload does not touch the files
     * @throws DomainException
     */
    private function importDownloadFiles(array $data, int $userId): ?array
    {
        if (!isset($data['download_files']) || !is_array($data['download_files'])) {
            return null;
        }

        $ids = [];
        foreach ($data['download_files'] as $file) {
            $raw = is_scalar($file) ? trim((string) $file) : '';
            if ($raw === '') {
                continue;
            }
            $id = $this->importImage($raw, $userId);
            if ($id === null) {
                throw new DomainException('Could not import a "download_files" entry. Use a media ID, an absolute https:// URL, or base64 data.');
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string[]> $enums
     * @return array<string, mixed>
     * @throws DomainException when a text field is not a scalar, a value is
     *                         unknown or a link is not http(s)
     */
    private static function normalizeStrings(array $data, array $enums = self::ENUM_FIELDS): array
    {
        foreach (self::STRING_FIELDS as $field) {
            if (!isset($data[$field])) {
                continue;
            }
            if (!is_scalar($data[$field])) {
                throw new DomainException("\"{$field}\" must be a string.");
            }
            $data[$field] = (string) $data[$field];
        }

        foreach ($enums as $field => $allowed) {
            if (isset($data[$field]) && !in_array($data[$field], $allowed, true)) {
                throw new DomainException("Invalid \"{$field}\". Allowed: " . implode(', ', $allowed) . '.');
            }
        }

        // Both end up as links or are opened by the server.
        foreach (['download_url', 'manual_url'] as $field) {
            $url = trim($data[$field] ?? '');
            if ($url !== '' && !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                throw new DomainException("\"{$field}\" must be an http(s) URL.");
            }
        }

        return $data;
    }

    private static function toFloat(mixed $value): float
    {
        return is_scalar($value) ? (float) str_replace(',', '.', (string) $value) : 0.0;
    }

    private function resolveCategoryIds(array $identifiers): array
    {
        $ids = [];
        foreach ($identifiers as $idnt) {
            if (is_numeric($idnt)) {
                $ids[] = (int) $idnt;
            } else {
                $cat = $this->categories->findBySlug(new Slug((string) $idnt));
                if ($cat) {
                    $ids[] = $cat->getId();
                }
            }
        }
        return array_unique($ids);
    }

    /**
     * Resolves gallery references before the product row is written, so a
     * failed import cannot leave a half-created or half-updated product behind.
     *
     * @return int[]
     */
    private function resolveGalleryIds(array $galleryData, int $userId): array
    {
        $ids = [];
        foreach ($galleryData as $img) {
            $raw = trim((string) $img);
            if ($raw === '') {
                continue;
            }
            $id = $this->importImage($raw, $userId);
            if ($id === null) {
                throw new DomainException('Could not import a "gallery" image. Use media IDs, absolute https:// URLs, or base64 image data.');
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /** @param array<string, mixed> $variationsData */
    private static function validateVariationsBeforeSave(array $variationsData): void
    {
        foreach ($variationsData as $vData) {
            if (!is_array($vData)) {
                throw new DomainException('Each "variations" entry must be an object.');
            }
            if (array_key_exists('price', $vData) && $vData['price'] !== null) {
                self::parseNonNegativeFloat($vData['price'], 'variation price');
            }
            if (array_key_exists('sale_price', $vData) && $vData['sale_price'] !== null) {
                $raw = $vData['sale_price'];
                if (!is_scalar($raw) || trim((string) $raw) !== '') {
                    self::parseNonNegativeFloat($raw, 'variation sale_price');
                }
            }
            if (array_key_exists('shipping_cost', $vData) && $vData['shipping_cost'] !== null) {
                $raw = $vData['shipping_cost'];
                if (!is_scalar($raw) || trim((string) $raw) !== '') {
                    self::parseNonNegativeFloat($raw, 'variation shipping_cost');
                }
            }
            foreach (['sale_price_start', 'sale_price_end'] as $dateField) {
                if (array_key_exists($dateField, $vData) && $vData[$dateField] !== null) {
                    self::parseSaleDate($vData[$dateField], 'variation ' . $dateField);
                }
            }
        }
    }

    private static function parseNonNegativeFloat(mixed $value, string $field): float
    {
        if (!is_scalar($value)) {
            throw new DomainException("\"{$field}\" must be a number.");
        }

        $raw = str_replace(',', '.', trim((string) $value));
        if ($raw === '' || !is_numeric($raw)) {
            throw new DomainException("\"{$field}\" must be a number.");
        }

        $number = (float) $raw;
        if (!is_finite($number) || $number < 0.0) {
            throw new DomainException("\"{$field}\" cannot be negative.");
        }

        return $number;
    }

    /**
     * Imports variation images and download files before the product row is
     * written, so a failed import cannot leave a half-saved product behind.
     *
     * @param array<int|string, mixed> $variationsData
     * @return array<int|string, array{has_image: bool, image_id?: int, download_file_ids?: int[]}>
     */
    private function resolveVariationMedia(array $variationsData, int $userId): array
    {
        $resolved = [];
        foreach ($variationsData as $index => $vData) {
            if (!is_array($vData)) {
                continue;
            }

            $entry = ['has_image' => false];
            if (isset($vData['image'])) {
                $raw = is_scalar($vData['image']) ? trim((string) $vData['image']) : '';
                if ($raw !== '') {
                    $imageId = $this->importImage($raw, $userId);
                    if ($imageId === null) {
                        throw new DomainException('Could not import a variation "image". Use a media ID, an absolute https:// URL, or base64 image data.');
                    }
                    $entry['has_image'] = true;
                    $entry['image_id']  = $imageId;
                }
            }

            if (isset($vData['download_files']) && is_array($vData['download_files'])) {
                $ids = [];
                foreach ($vData['download_files'] as $file) {
                    $raw = is_scalar($file) ? trim((string) $file) : '';
                    if ($raw === '') {
                        continue;
                    }
                    $id = $this->importImage($raw, $userId);
                    if ($id === null) {
                        throw new DomainException('Could not import a variation "download_files" entry. Use a media ID, an absolute https:// URL, or base64 data.');
                    }
                    $ids[] = $id;
                }
                $entry['download_file_ids'] = $ids;
            }

            $resolved[$index] = $entry;
        }

        return $resolved;
    }

    private function saveVariations(Product $p, array $variationsData, array $resolvedMedia = []): void
    {
        $allowedUnits = ['piece', 'g', 'kg', 'oz', 'lb', 'ml', 'l', 'fl_oz', 'gal', 'm', 'm2', 'ft', 'ft2'];
        $variations   = [];
        $existing     = [];
        foreach ($this->products->findVariationsByProductId((int) $p->getId()) as $row) {
            $existing[(int) $row['id']] = $row;
        }
        $enums = [
            'shipping_class' => ['use_parent', 'use_global', 'free', 'digital', 'custom', 'do_not_ship'],
            'vat_mode'       => ['use_parent', 'use_global', 'custom'],
        ];
        foreach ($variationsData as $index => $vData) {
            if (!is_array($vData)) {
                throw new DomainException('Each "variations" entry must be an object.');
            }
            $vData = self::normalizeStrings($vData, $enums);
            $old   = is_scalar($vData['id'] ?? null) ? ($existing[(int) $vData['id']] ?? null) : null;
            if ($old !== null) {
                // Partial payload: omitted fields keep their stored value.
                $old['attributes']                 = json_decode((string) ($old['attributes'] ?? ''), true) ?: [];
                $old['shipping_country_overrides'] = json_decode((string) ($old['shipping_country_overrides'] ?? ''), true) ?: [];
                $old['manual_documents']           = $this->decodeManualDocuments($old['manual_documents'] ?? null);
                $vData += $old;
            }
            $v = [
                'id'                         => $old !== null ? (int) $old['id'] : null,
                'attributes'                 => $vData['attributes']                 ?? [],
                'sku'                        => $vData['sku']                        ?? null,
                'price'                      => self::toFloat($vData['price'] ?? 0),
                'sale_price'                 => isset($vData['sale_price']) && is_scalar($vData['sale_price']) && trim((string) $vData['sale_price']) !== ''
                    ? self::toFloat($vData['sale_price']) : null,
                'sale_price_start'           => self::formatSaleDate($vData['sale_price_start'] ?? null),
                'sale_price_end'             => self::formatSaleDate($vData['sale_price_end'] ?? null),
                'stock_quantity'             => (int) ($vData['stock_quantity']      ?? 0),
                'stock_status'               => isset($vData['stock_status'])
                    ? self::normalizeStockStatus((string) $vData['stock_status']) : 'in_stock',
                'download_mode'              => $vData['download_mode']              ?? 'use_parent',
                'download_url'               => $vData['download_url']               ?? null,
                'download_url_proxy'         => !empty($vData['download_url_proxy']),
                'image_id'                   => $old['image_id']            ?? null,
                'download_file_id'           => $old['download_file_id']    ?? null,
                'download_file_ids'          => $old['download_file_ids']   ?? [],
                'shipping_time_min'          => $vData['shipping_time_min'] ?? null,
                'shipping_time_max'          => $vData['shipping_time_max'] ?? null,
                'weight'                     => isset($vData['weight']) ? self::toFloat($vData['weight']) : null,
                'length'                     => isset($vData['length']) ? self::toFloat($vData['length']) : null,
                'width'                      => isset($vData['width']) ? self::toFloat($vData['width']) : null,
                'height'                     => isset($vData['height']) ? self::toFloat($vData['height']) : null,
                'download_limit'             => (int) ($vData['download_limit']      ?? 0),
                'download_expiry_days'       => (int) ($vData['download_expiry_days'] ?? 0),
                'shipping_class'             => $vData['shipping_class']             ?? 'use_parent',
                'shipping_cost'              => isset($vData['shipping_cost']) ? self::toFloat($vData['shipping_cost']) : null,
                'shipping_country_overrides' => $vData['shipping_country_overrides'] ?? [],
                'vat_mode'                   => $vData['vat_mode']                   ?? 'use_parent',
                'vat_rate'                   => isset($vData['vat_rate']) ? self::toFloat($vData['vat_rate']) : null,
                'refund_mode'                => $vData['refund_mode']                ?? 'use_parent',
                'batch_number'               => trim((string) ($vData['batch_number'] ?? '')) ?: null,
                'warranty_months'            => $this->normalizeWarrantyMonths($vData['warranty_months'] ?? null),
                'unit'                       => in_array((string) ($vData['unit'] ?? ''), $allowedUnits, true)
                    ? (string) $vData['unit'] : null,
                'base_amount'                => isset($vData['base_amount']) && $vData['base_amount'] !== ''
                    ? max(0.0, (float) str_replace(',', '.', (string) $vData['base_amount'])) : null,
                'manual_documents'           => $this->normalizeManualDocuments($vData['manual_documents'] ?? []),
            ];

            $media = $resolvedMedia[$index] ?? null;
            if (is_array($media)) {
                if (($media['has_image'] ?? false) === true) {
                    $v['image_id'] = $media['image_id'] ?? null;
                }
                if (array_key_exists('download_file_ids', $media)) {
                    $v['download_file_id']  = null;
                    $v['download_file_ids'] = $media['download_file_ids'];
                }
            }

            $variations[] = $v;
        }
        $this->products->saveVariations((int) $p->getId(), $variations);
    }

    /**
     * @return list<array{type: string, value: int|string, label: string, name: string, url: string}>
     */
    /**
     * Warranty months shared with the admin UI: an empty value means "inherit"
     * (NULL), 0 means no warranty information, and the upper bound mirrors the
     * admin normaliser.
     */
    private function normalizeWarrantyMonths(mixed $value): ?int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        return max(0, min(1200, (int) $value));
    }

    private function normalizeManualDocuments(mixed $input): array
    {
        if (!is_array($input)) {
            return [];
        }

        $documents = [];
        foreach ($input as $document) {
            if (!is_array($document)) {
                continue;
            }
            $type  = (string) ($document['type'] ?? '');
            $label = trim((string) ($document['label'] ?? ''));

            if ($type === 'url') {
                $url    = trim((string) ($document['url'] ?? $document['value'] ?? ''));
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                if ($url === '' || !in_array($scheme, ['http', 'https'], true)) {
                    continue;
                }
                $documents[] = ['type' => 'url', 'value' => $url, 'label' => $label, 'name' => '', 'url' => $url];
                continue;
            }

            if ($type === 'file') {
                $fileId = (int) ($document['value'] ?? 0);
                if ($fileId <= 0) {
                    continue;
                }
                $media = $this->mediaRepo->findById($fileId);
                if ($media === null) {
                    continue;
                }
                $documents[] = [
                    'type'  => 'file',
                    'value' => $fileId,
                    'label' => $label,
                    'name'  => $media->getOriginalName() ?: $media->getFilename(),
                    'url'   => $media->getUrl(site_url('/uploads')),
                ];
            }
        }

        return $documents;
    }

    /** @return list<array{type: string, value: int|string, label: string, name: string, url: string}> */
    private function decodeManualDocuments(mixed $documents): array
    {
        if (is_string($documents)) {
            $decoded = json_decode($documents, true);

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($documents) ? $documents : [];
    }

    private function importImage(string $input, int $userId): ?int
    {
        return $this->imageImporter->importFromInput($input, $userId);
    }

    /**
     * Normalize WooCommerce-style stock flags to the canonical Vale value
     * (in_stock|out_of_stock|on_backorder).
     *
     * @throws DomainException for unknown values, which would be unsellable
     */
    private static function normalizeStockStatus(string $status): string
    {
        return match (strtolower(trim($status))) {
            '', 'in_stock', 'instock', 'in stock'                                => 'in_stock',
            'out_of_stock', 'outofstock', 'out of stock'                         => 'out_of_stock',
            'on_backorder', 'backorder', 'onbackorder', 'notify', 'on backorder' => 'on_backorder',
            default                                                              => throw new DomainException('Invalid "stock_status". Allowed: in_stock, out_of_stock, on_backorder.'),
        };
    }

    /**
     * Accept a dimensions string as-is or a WooCommerce-style
     * {length, width, height} object, normalized to "L x W x H".
     */
    private static function normalizeDimensions(mixed $dimensions): ?string
    {
        if (is_array($dimensions)) {
            $parts = [];
            foreach (['length', 'width', 'height'] as $key) {
                if (isset($dimensions[$key]) && trim((string) $dimensions[$key]) !== '') {
                    $parts[] = trim((string) $dimensions[$key]);
                }
            }
            return $parts === [] ? null : implode(' x ', $parts);
        }
        $raw = trim((string) $dimensions);
        return $raw === '' ? null : $raw;
    }

    /**
     * @throws DomainException
     */
    private static function parseSaleDate(mixed $value, string $field): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if (!is_scalar($value)) {
            throw new DomainException("Invalid datetime for \"{$field}\". Use ISO-8601, e.g. 2026-12-01T00:00:00+00:00.");
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($raw);
        } catch (\Throwable) {
            throw new DomainException("Invalid datetime for \"{$field}\". Use ISO-8601, e.g. 2026-12-01T00:00:00+00:00.");
        }

        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            throw new DomainException("Invalid datetime for \"{$field}\". Use ISO-8601, e.g. 2026-12-01T00:00:00+00:00.");
        }

        return $date;
    }

    private static function formatSaleDate(mixed $value): ?string
    {
        return self::parseSaleDate($value, 'sale_price date')?->format('Y-m-d H:i:s');
    }

    /**
     * @throws DomainException
     * @return int[]
     */
    private static function normalizeIdList(mixed $value, string $field): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw new DomainException("\"{$field}\" must be an array of product IDs.");
        }
        $ids = [];
        foreach ($value as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }
        return array_values(array_unique($ids));
    }

    /** @param array<string, mixed> $data */
    private function json(ResponseInterface $response, array $data): ResponseInterface
    {
        $response->getBody()->write(json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        ));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private function error(ResponseInterface $response, int $status, string $message): ResponseInterface
    {
        return $this->json($response->withStatus($status), ['error' => $message]);
    }

    /**
     * @param bool $withDownloads Paid files and their source URL are the
     *                            product itself, so only write tokens get them.
     * @return array<string, mixed>
     */
    private function serialize(Product $p, bool $withDownloads = true): array
    {
        $siteUrl = __require_app_url();

        $urls        = [];
        $getMediaUrl = function (?int $id) use ($siteUrl, &$urls) {
            if (!$id) {
                return null;
            }
            if (!array_key_exists($id, $urls)) {
                $m         = $this->mediaRepo->findById($id);
                $urls[$id] = $m ? $siteUrl . $m->getUrl() : null;
            }
            return $urls[$id];
        };

        $gallery = array_map(
            $getMediaUrl,
            $this->products->findGalleryImageIds((int) $p->getId())
        );
        $dlFiles = $withDownloads
            ? array_map($getMediaUrl, $this->products->findDownloadFileIds((int) $p->getId()))
            : [];

        $variations = array_map(function ($v) use ($getMediaUrl, $withDownloads) {
            $attrs = is_string($v['attributes']) ? json_decode($v['attributes'], true) : $v['attributes'];
            $dlv   = $withDownloads
                ? array_map(
                    $getMediaUrl,
                    $v['download_file_ids'] ?? $this->products->findVariationDownloadFileIds((int) $v['id'])
                )
                : [];

            return [
                'id'                         => $v['id'],
                'sku'                        => $v['sku'],
                'price'                      => (float) $v['price'],
                'sale_price'                 => isset($v['sale_price']) ? (float) $v['sale_price'] : null,
                'sale_price_start'           => !empty($v['sale_price_start'])
                    ? (new \DateTimeImmutable((string) $v['sale_price_start']))->format(\DateTimeInterface::ATOM) : null,
                'sale_price_end'             => !empty($v['sale_price_end'])
                    ? (new \DateTimeImmutable((string) $v['sale_price_end']))->format(\DateTimeInterface::ATOM) : null,
                'stock_quantity'             => (int) $v['stock_quantity'],
                'stock_status'               => $v['stock_status'],
                'image_url'                  => $getMediaUrl((int) ($v['image_id'] ?? 0)),
                'attributes'                 => $attrs,
                'download_mode'              => $v['download_mode'] ?? 'use_parent',
                'download_url'               => $withDownloads ? ($v['download_url'] ?? null) : null,
                'download_limit'             => (int) ($v['download_limit'] ?? 0),
                'download_expiry_days'       => (int) ($v['download_expiry_days'] ?? 0),
                'download_files'             => $dlv,
                'shipping_class'             => $v['shipping_class'] ?? 'use_parent',
                'shipping_cost'              => isset($v['shipping_cost']) ? (float) $v['shipping_cost'] : null,
                'shipping_country_overrides' => is_string($v['shipping_country_overrides'])
                    ? json_decode($v['shipping_country_overrides'], true)
                    : $v['shipping_country_overrides'],
                'vat_mode'                                   => $v['vat_mode'] ?? 'use_parent',
                'vat_rate'                                   => isset($v['vat_rate']) ? (float) $v['vat_rate'] : null,
                                'refund_mode'                => $v['refund_mode']  ?? 'use_parent',
                'batch_number'                               => $v['batch_number'] ?? null,
                'warranty_months'                            => isset($v['warranty_months']) && $v['warranty_months'] !== null
                    ? (int) $v['warranty_months'] : null,
                'unit'                                       => $v['unit']         ?? null,
                'base_amount'                                => isset($v['base_amount']) ? (float) $v['base_amount'] : null,
                'manual_documents'                           => $this->decodeManualDocuments($v['manual_documents'] ?? null),
            ];
        }, $this->products->findVariationsByProductId((int) $p->getId()));

        return [
            'id'                 => $p->getId(),
            'slug'               => (string) $p->getSlug(),
            'name'               => $p->getName(),
            'sku'                => $p->getSku(),
            'type'               => $p->getType(),
            'price'              => $p->getPrice(),
            'sale_price'         => $p->getSalePrice(),
            'sale_price_start'   => $p->getSalePriceStart()?->format(\DateTimeInterface::ATOM),
            'sale_price_end'     => $p->getSalePriceEnd()?->format(\DateTimeInterface::ATOM),
            'on_sale'            => $p->isSaleActive(),
            'effective_price'    => $p->getEffectivePrice(),
            'short_description'  => $p->getShortDescription(),
            'description'        => $p->getDescription(),
            'status'             => $p->getStatus(),
            'stock_status'       => $p->getStockStatus(),
            'stock_quantity'     => $p->getStockQuantity(),
            'category_ids'       => $p->getCategoryIds(),
            'upsell_ids'         => $p->getUpsellIds(),
            'cross_sell_ids'     => $p->getCrossSellIds(),
            'featured_image_url' => $getMediaUrl($p->getFeaturedImageId()),
            'gallery'            => $gallery,
            'variations'         => $variations,
            // GMC
            'gtin'                    => $p->getGtin(),
            'mpn'                     => $p->getMpn(),
            'brand'                   => $p->getBrand(),
            'google_product_category' => $p->getGoogleProductCategory(),
            'condition'               => $p->getCondition(),
            'gender'                  => $p->getGender(),
            'age_group'               => $p->getAgeGroup(),
            'color'                   => $p->getColor(),
            'size'                    => $p->getSize(),
            'material'                => $p->getMaterial(),
            'pattern'                 => $p->getPattern(),
            'custom_label_0'          => $p->getCustomLabel0(),
            'custom_label_1'          => $p->getCustomLabel1(),
            'custom_label_2'          => $p->getCustomLabel2(),
            'custom_label_3'          => $p->getCustomLabel3(),
            'custom_label_4'          => $p->getCustomLabel4(),
            'gmc_exclude'             => $p->isGmcExclude(),
            // Digital
            'download_source'      => $p->getDownloadSource(),
            'download_url'         => $withDownloads ? $p->getDownloadUrl() : null,
            'download_limit'       => $p->getDownloadLimit(),
            'download_expiry_days' => $p->getDownloadExpiryDays(),
            'download_files'       => $dlFiles,
            // Meta/Other
            'meta_title'                 => $p->getMetaTitle(),
            'meta_description'           => $p->getMetaDescription(),
            'comment_status'             => $p->getCommentStatus(),
            'vote_status'                => $p->getVoteStatus(),
            'total_sold'                 => $p->getTotalSold(),
            'vat_mode'                   => $p->getVatMode(),
            'vat_rate'                   => $p->getVatRate(),
            'refund_mode'                => $p->getRefundMode(),
            'shipping_class'             => $p->getShippingClass(),
            'shipping_cost'              => $p->getShippingCost(),
            'weight'                     => $p->getWeight(),
            'dimensions'                 => $p->getDimensions(),
            'min_age'                    => $p->getMinAge(),
            'batch_number'               => $p->getBatchNumber(),
            'unit'                       => $p->getUnit(),
            'base_amount'                => $p->getBaseAmount(),
            'manufacturer_name'          => $p->getManufacturerName(),
            'manufacturer_address'       => $p->getManufacturerAddress(),
            'eu_responsible_name'        => $p->getEuResponsibleName(),
            'eu_responsible_address'     => $p->getEuResponsibleAddress(),
            'country_of_origin'          => $p->getCountryOfOrigin(),
            'safety_warnings'            => $p->getSafetyWarnings(),
            'warranty_months'            => $p->getWarrantyMonths(),
            'manual_url'                 => $p->getManualUrl(),
            'manual_label'               => $p->getManualLabel(),
            'digital_waiver'             => $p->hasDigitalWaiver(),
            'shipping_country_overrides' => $p->getShippingCountryOverrides(),
            'vat_country_overrides'      => $p->getVatCountryOverrides(),
            'created_at'                 => $p->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'updated_at'                 => $p->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }
}
