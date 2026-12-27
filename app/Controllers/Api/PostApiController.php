<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ValeApp\Application\Content\SavePostUseCase;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\CategoryRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Content\Repository\TagRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Exception\DomainException;
use ValeApp\Domain\Shared\Exception\ValidationException;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Media\RemoteImageImporter;

final class PostApiController
{
    /** Statuses accepted by the ?status= listing filter. */
    private const STATUSES = ['published', 'draft', 'scheduled', 'unlisted', 'expired', 'archived', 'trash'];

    private const WRITE_ABILITY      = 'write:posts';
    private const PAGE_WRITE_ABILITY = 'write:pages';

    private const MAX_PAGE = 1_000_000;

    public function __construct(
        private readonly PostRepositoryInterface $posts,
        private readonly SavePostUseCase $savePost,
        private readonly TagRepositoryInterface $tags,
        private readonly CategoryRepositoryInterface $categories,
        private readonly RemoteImageImporter $imageImporter,
        private readonly EventDispatcherInterface $events,
    ) {
    }

    /** GET /api/v1/posts */
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $params  = $request->getQueryParams();
        $page    = min(self::MAX_PAGE, max(1, (int) ($params['page'] ?? 1)));
        $perPage = min(100, max(1, (int) ($params['per_page'] ?? 15)));

        try {
            $status = ApiStatusFilter::parse($params['status'] ?? null, self::STATUSES);
        } catch (ValidationException $e) {
            return $this->validationError($response, $e);
        }

        $abilities = (string) $request->getAttribute('api_abilities', '');
        if (ApiStatusFilter::needsWriteAccess($status)
            && !ApiStatusFilter::tokenHasAbility($abilities, self::WRITE_ABILITY)) {
            return $this->unpublishedForbidden($response, self::WRITE_ABILITY);
        }

        $filters = ['content_type' => 'post'];
        if ($status !== null) {
            $filters['status'] = $status;
        }

        $posts = $this->posts->findAll(new Pagination($page, $perPage), $filters);
        $total = $this->posts->count($filters);

        return $this->json($response, [
            'data' => array_map(fn (Post $p) => $this->withoutMembersOnlyBody($request, $p, $this->serializePost($p), self::WRITE_ABILITY), $posts),
            'meta' => [
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => (int) ceil($total / $perPage),
                'status'      => $status ?? 'all',
            ],
        ]);
    }

    /** POST /api/v1/posts or /api/v1/pages */
    public function store(ServerRequestInterface $request, ResponseInterface $response, array $args = []): ResponseInterface
    {
        return $this->saveContent($request, $response, null);
    }

    /** PUT /api/v1/posts/{id} or /api/v1/pages/{id} */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id   = (int) ($args['id'] ?? 0);
        $post = $this->posts->findById($id);
        // /posts must not reach pages (or other types): the route's ability
        // covers one type only, and saving would convert the record.
        if ($post === null || $post->getContentType() !== $request->getAttribute('_content_type', 'post')) {
            return $this->error($response, 404, 'Not Found');
        }
        return $this->saveContent($request, $response, $id);
    }

    /** DELETE /api/v1/posts/{id} or /api/v1/pages/{id} */
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id   = (int) ($args['id'] ?? 0);
        $post = $this->posts->findById($id);
        if ($post === null) {
            return $this->error($response, 404, 'Not Found');
        }

        $ability = $post->getContentType() === 'page' ? 'delete:pages' : 'delete:posts';
        if (!ApiStatusFilter::tokenHasAbility($request->getAttribute('api_abilities', ''), $ability)) {
            return $this->error($response, 404, 'Not Found');
        }

        $this->posts->delete($id);
        $this->events->doAction('post.deleted', $post);

        return $this->json($response, ['message' => 'Deleted']);
    }

    private function saveContent(ServerRequestInterface $request, ResponseInterface $response, ?int $id): ResponseInterface
    {
        $contentType = $request->getAttribute('_content_type', 'post');
        $input       = (array) $request->getParsedBody();
        $userId      = (int) $request->getAttribute('api_user_id');

        try {
            $data = $this->buildUseCaseData($input, $userId, $contentType, $id);
            $post = $this->savePost->execute($data, $id);

            // Persist an explicit publish date even outside scheduled status
            if (!empty($data['_explicit_date'])) {
                $post->setPublishedAt($data['_explicit_date']);
                $post = $this->posts->save($post);
            }
        } catch (ValidationException $e) {
            return $this->validationError($response, $e);
        }

        $isNew = $id === null;
        $this->events->doAction($isNew ? 'post.created' : 'post.updated', $post);
        if ($post->getStatus() === 'published') {
            $this->events->doAction('post.published', $post);
        }

        return $this->json($response->withStatus($isNew ? 201 : 200), [
            'message' => $isNew ? 'Content created' : 'Content updated',
            'data'    => $this->serializePost($post),
        ]);
    }

    /**
     * Maps API input onto SavePostUseCase data, merging with the existing
     * entity on updates so partial payloads are supported.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function buildUseCaseData(array $input, int $userId, string $contentType, ?int $id): array
    {
        $existing = $id !== null ? $this->posts->findById($id) : null;

        $pick = static function (string $key, mixed $fallback) use ($input): mixed {
            return array_key_exists($key, $input) && $input[$key] !== null ? $input[$key] : $fallback;
        };

        $title       = (string) $pick('title', $existing?->getTitle() ?? '');
        $body        = $pick('body', $pick('html', $existing?->getBody()));
        $excerpt     = $pick('excerpt', $existing?->getExcerpt());
        $status      = (string) $pick('status', $existing?->getStatus() ?? 'draft');
        $language    = (string) $pick('language', $existing?->getLanguage() ?? 'en');
        $authorId    = (int) $pick('author_id', $existing?->getAuthorId() ?? $userId);
        $metaTitle   = $pick('meta_title', $existing?->getMetaTitle());
        $metaDesc    = $pick('meta_description', $existing?->getMetaDescription());
        $publishedAt = $input['published_at'] ?? null;

        $featuredImageId = $existing?->getFeaturedImageId();
        if (!empty($input['featured_image'])) {
            $featuredImageId = $this->imageImporter->importFromInput((string) $input['featured_image'], $userId)
                ?? $featuredImageId;
        }

        $categoryIds = $existing?->getCategoryIds() ?? [];
        if (isset($input['categories']) && is_array($input['categories'])) {
            $categoryIds = [];
            foreach ($input['categories'] as $cid) {
                $cid = (int) $cid;
                if ($cid > 0 && $this->categories->findById($cid) !== null) {
                    $categoryIds[] = $cid;
                }
            }
            $categoryIds = array_values(array_unique($categoryIds));
        }

        $tagIds = $existing?->getTagIds() ?? [];
        if (isset($input['tags']) && is_array($input['tags'])) {
            $names       = array_map(static fn ($t): string => trim((string) $t), $input['tags']);
            $tagEntities = $this->tags->findOrCreateByNames(array_filter($names), $contentType, $language);
            $tagIds      = array_map(static fn ($t): int => $t->getId(), $tagEntities);
        }

        $data = [
            'title'             => $title,
            'slug'              => (string) $pick('slug', (string) $existing?->getSlug()),
            'body'              => $body    !== null ? (string) $body : null,
            'excerpt'           => $excerpt !== null ? (string) $excerpt : null,
            'status'            => $status,
            'content_type'      => $contentType,
            'language'          => $language,
            'author_id'         => $authorId > 0 ? $authorId : $userId,
            'featured_image_id' => $featuredImageId,
            'meta_title'        => $metaTitle !== null ? (string) $metaTitle : null,
            'meta_description'  => $metaDesc  !== null ? (string) $metaDesc : null,
            'category_ids'      => $categoryIds,
            'tag_ids'           => $tagIds,
            'create_redirect'   => false,
        ];

        if ($existing !== null) {
            $data += $this->fieldsTheApiDoesNotEdit($existing);

            // A date that already passed would be rejected as new input; the
            // entry stays expired instead of quietly going public again.
            $expiresAt = $existing->getExpiresAt();
            if ($expiresAt !== null && $expiresAt > new \DateTimeImmutable()) {
                $data['expires_at'] = $expiresAt->format('Y-m-d\TH:i');
            } elseif ($expiresAt !== null && !isset($input['status']) && $status === 'published') {
                $data['status'] = 'expired';
            }
        }

        if ($publishedAt !== null && $publishedAt !== '') {
            $ts                     = self::parsePublishedAt($publishedAt);
            $data['status']         = $ts !== null && $ts > new \DateTimeImmutable() ? 'scheduled' : $status;
            $data['published_at']   = $ts?->format('Y-m-d\TH:i');
            $data['_explicit_date'] = $ts;
        }

        return $data;
    }

    /**
     * @throws ValidationException when the value is not a real calendar date
     */
    private static function parsePublishedAt(mixed $value): ?\DateTimeImmutable
    {
        if (!is_scalar($value)) {
            throw ValidationException::withMessages(['published_at' => 'The published_at field must be a valid date.']);
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        foreach ([\DateTimeInterface::ATOM, 'Y-m-d H:i:s', 'Y-m-d\TH:i'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $raw);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($parsed !== false
                && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $parsed;
            }
        }

        throw ValidationException::withMessages(['published_at' => 'The published_at field must be a valid date.']);
    }

    /**
     * The use case resets every field it does not receive, so an update has to
     * hand back what the API cannot change (access rules above all).
     *
     * @return array<string, mixed>
     */
    private function fieldsTheApiDoesNotEdit(Post $post): array
    {
        return [
            'parent_id'      => $post->getParentId(),
            'sort_order'     => $post->getSortOrder(),
            'comment_status' => $post->getCommentStatus(),
            'page_template'  => $post->getPageTemplate(),
            'hide_title'     => $post->isHideTitle(),
            'rss_exclude'    => $post->isRssExcluded(),
            'access_tags'    => $post->getAccessTags(),
            'meta'           => $post->getMeta(),
            'swap_post_id'   => $post->getSwapPostId(),
        ];
    }

    /** GET /api/v1/posts/{slug} */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $slug = new Slug($args['slug']);
        } catch (DomainException) {
            return $this->error($response, 404, 'Not Found');
        }

        $post = $this->posts->findBySlug($slug, 'post');
        if ($post === null || $post->getStatus() === 'trash') {
            return $this->error($response, 404, 'Not Found');
        }

        $abilities = (string) $request->getAttribute('api_abilities', '');
        if (!ApiStatusFilter::isPubliclyReadable($post->getStatus())
            && !ApiStatusFilter::tokenHasAbility($abilities, self::WRITE_ABILITY)) {
            return $this->error($response, 404, 'Not Found');
        }

        return $this->json($response, [
            'data' => $this->withoutMembersOnlyBody($request, $post, $this->serializePost($post), self::WRITE_ABILITY),
        ]);
    }

    /** GET /api/v1/pages */
    public function pageIndex(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $params  = $request->getQueryParams();
        $page    = min(self::MAX_PAGE, max(1, (int) ($params['page'] ?? 1)));
        $perPage = min(100, max(1, (int) ($params['per_page'] ?? 15)));

        try {
            $status = ApiStatusFilter::parse($params['status'] ?? null, self::STATUSES);
        } catch (ValidationException $e) {
            return $this->validationError($response, $e);
        }

        $abilities = (string) $request->getAttribute('api_abilities', '');
        if (ApiStatusFilter::needsWriteAccess($status)
            && !ApiStatusFilter::tokenHasAbility($abilities, self::PAGE_WRITE_ABILITY)) {
            return $this->unpublishedForbidden($response, self::PAGE_WRITE_ABILITY);
        }

        $filters = ['content_type' => 'page'];
        if ($status !== null) {
            $filters['status'] = $status;
        }

        $pages = $this->posts->findAll(new Pagination($page, $perPage), $filters);
        $total = $this->posts->count($filters);

        return $this->json($response, [
            'data' => array_map(fn (Post $p) => $this->withoutMembersOnlyBody($request, $p, $this->serializePage($p), self::PAGE_WRITE_ABILITY), $pages),
            'meta' => [
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => (int) ceil($total / $perPage),
                'status'      => $status ?? 'all',
            ],
        ]);
    }

    /** GET /api/v1/pages/{slug} */
    public function pageShow(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $slug = new Slug($args['slug']);
        } catch (DomainException) {
            return $this->error($response, 404, 'Not Found');
        }

        $page = $this->posts->findBySlug($slug, 'page');
        if ($page === null || $page->getStatus() === 'trash') {
            return $this->error($response, 404, 'Not Found');
        }

        $abilities = (string) $request->getAttribute('api_abilities', '');
        if (!ApiStatusFilter::isPubliclyReadable($page->getStatus())
            && !ApiStatusFilter::tokenHasAbility($abilities, self::PAGE_WRITE_ABILITY)) {
            return $this->error($response, 404, 'Not Found');
        }

        return $this->json($response, [
            'data' => $this->withoutMembersOnlyBody($request, $page, $this->serializePage($page), self::PAGE_WRITE_ABILITY),
        ]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function validationError(ResponseInterface $response, ValidationException $e): ResponseInterface
    {
        return $this->json($response->withStatus(422), [
            'error'  => 'Validation failed',
            'errors' => $e->getErrors(),
        ]);
    }

    private function unpublishedForbidden(ResponseInterface $response, string $ability): ResponseInterface
    {
        return $this->json($response->withStatus(403), [
            'error'   => 'Forbidden',
            'message' => 'Listing unpublished content requires the ' . $ability . ' ability.',
        ]);
    }

    /** @param array<string, mixed> $data */
    private function json(ResponseInterface $response, array $data): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private function error(ResponseInterface $response, int $status, string $message): ResponseInterface
    {
        return $this->json($response->withStatus($status), ['error' => $message]);
    }

    /**
     * The site shows this body to paying members only, so a token that merely
     * reads public content does not get it either.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withoutMembersOnlyBody(ServerRequestInterface $request, Post $post, array $data, string $ability): array
    {
        $data['restricted'] = $post->getAccessTags() !== [];
        if ($data['restricted'] && !ApiStatusFilter::tokenHasAbility($request->getAttribute('api_abilities', ''), $ability)) {
            $data['body'] = null;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function serializePost(Post $post): array
    {
        return [
            'id'           => $post->getId(),
            'slug'         => (string) $post->getSlug(),
            'title'        => $post->getTitle(),
            'excerpt'      => $post->getExcerpt(),
            'body'         => $post->getBody(),
            'status'       => $post->getStatus(),
            'published_at' => $post->getPublishedAt()?->format(\DateTimeInterface::ATOM),
            'categories'   => $post->getCategoryIds(),
            'tags'         => $post->getTagIds(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializePage(Post $page): array
    {
        return [
            'id'       => $page->getId(),
            'slug'     => (string) $page->getSlug(),
            'title'    => $page->getTitle(),
            'excerpt'  => $page->getExcerpt(),
            'body'     => $page->getBody(),
            'status'   => $page->getStatus(),
            'order'    => $page->getSortOrder(),
            'parentId' => $page->getParentId(),
        ];
    }
}
