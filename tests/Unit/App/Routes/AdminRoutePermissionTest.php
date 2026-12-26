<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\App\Routes;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use ValeApp\App\Middleware\AdminCacheBustMiddleware;
use ValeApp\App\Middleware\AdminMiddleware;
use ValeApp\App\Middleware\AuthMiddleware;
use ValeApp\Domain\Content\Entity\ContentType;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Session\SessionManager;

/**
 * Drives the real routes/admin.php with stubbed controllers: 200 means the
 * permission layer let the request through to the controller.
 */
#[CoversNothing]
final class AdminRoutePermissionTest extends TestCase
{
    /** Mirrors the role matrix in database/seeds/InitialSeeder.php. */
    private const EDITOR = [
        'posts.list', 'posts.create', 'posts.edit', 'posts.edit_others', 'posts.delete', 'posts.publish',
        'pages.list', 'pages.create', 'pages.edit', 'pages.delete', 'pages.publish',
        'media.list', 'media.upload', 'media.delete',
        'forms.manage', 'newsletter.manage',
    ];

    private const SHOP_MANAGER = [
        'products.list', 'products.create', 'products.edit', 'products.delete',
        'orders.list', 'orders.edit', 'orders.delete',
    ];

    private const AUTHOR = ['posts.list', 'posts.create', 'posts.edit', 'media.list', 'media.upload'];

    /** @param string[] $permissions */
    private function statusFor(
        string $method,
        string $path,
        array $permissions,
        ?string $bulkAction = null,
        string $role = 'custom',
    ): int {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/admin' . $path)
            ->withAttribute('user_role', $role)
            ->withAttribute('user_permissions', $permissions);
        if ($bulkAction !== null) {
            $request = $request->withParsedBody(['action' => $bulkAction, 'ids' => '[1]']);
        }

        return $this->app()->handle($request)->getStatusCode();
    }

    private function app(): App
    {
        $session = $this->createStub(SessionManager::class);
        $types   = $this->createStub(ContentTypeRepositoryInterface::class);
        $types->method('findAll')->willReturn([new ContentType('Recipe', new Slug('recipe'))]);

        $passThrough = new class () implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request);
            }
        };
        $controller = new class () {
            /** @param array<int, mixed> $arguments */
            public function __call(string $name, array $arguments): ResponseInterface
            {
                return $arguments[1];
            }
        };

        $services = [
            SessionManager::class                 => $session,
            ContentTypeRepositoryInterface::class => $types,
            AuthMiddleware::class                 => $passThrough,
            AdminMiddleware::class                => $passThrough,
            AdminCacheBustMiddleware::class       => $passThrough,
        ];
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnCallback(
            static fn (string $id): object => $services[$id] ?? $controller,
        );

        $app = AppFactory::create(new ResponseFactory(), $container);
        (require dirname(__DIR__, 4) . '/routes/admin.php')($app);

        return $app;
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string[], 3: string, 4?: string}> */
    public static function guardedRoutes(): iterable
    {
        $content = ['posts.list'];
        $shop    = ['products.list'];
        $view    = ['settings.view'];

        yield 'create post' => ['POST', '/posts', $content, 'posts.create'];
        yield 'create post form' => ['GET', '/posts/create', $content, 'posts.create'];
        yield 'clone post' => ['POST', '/posts/1/clone', $content, 'posts.create'];
        yield 'preview post' => ['POST', '/posts/preview', $content, 'posts.edit'];
        yield 'edit post' => ['PUT', '/posts/1', $content, 'posts.edit'];
        yield 'delete post' => ['DELETE', '/posts/1', $content, 'posts.delete'];
        yield 'restore revision' => ['POST', '/posts/1/revisions/2/restore', $content, 'posts.edit'];
        yield 'delete revision' => ['POST', '/posts/1/revisions/2/delete', $content, 'posts.delete'];
        yield 'create category' => ['POST', '/categories', $content, 'posts.create'];
        yield 'edit category' => ['PUT', '/categories/1', $content, 'posts.edit'];
        yield 'delete category' => ['DELETE', '/categories/1', $content, 'posts.delete'];
        yield 'create tag' => ['POST', '/tags', $content, 'posts.create'];
        yield 'edit tag' => ['PUT', '/tags/1', $content, 'posts.edit'];
        yield 'delete tag' => ['DELETE', '/tags/1', $content, 'posts.delete'];
        yield 'edit comment' => ['POST', '/comments/1', $content, 'posts.edit'];
        yield 'moderate comment' => ['POST', '/comments/1/moderate', $content, 'posts.edit'];
        yield 'delete comment' => ['DELETE', '/comments/1', $content, 'posts.delete'];

        yield 'bulk delete posts' => ['POST', '/bulk/posts', $content, 'posts.delete', 'delete'];
        yield 'bulk draft posts' => ['POST', '/bulk/posts', $content, 'posts.edit', 'draft'];
        yield 'bulk delete comments' => ['POST', '/bulk/comments', $content, 'posts.delete', 'delete'];
        yield 'bulk approve comments' => ['POST', '/bulk/comments', $content, 'posts.edit', 'approve'];
        yield 'bulk delete products' => ['POST', '/bulk/products', $shop, 'products.delete', 'delete'];
        yield 'bulk publish products' => ['POST', '/bulk/products', $shop, 'products.edit', 'publish'];

        yield 'list content types' => ['GET', '/content-types', $content, 'settings.view'];
        yield 'create content type' => ['POST', '/content-types', [...$content, ...$view], 'settings.edit'];
        yield 'edit content type' => ['PUT', '/content-types/1', [...$content, ...$view], 'settings.edit'];
        yield 'delete content type' => ['DELETE', '/content-types/1', [...$content, ...$view], 'settings.edit'];
        yield 'toggle content type' => ['POST', '/content-types/1/toggle-active', $content, 'settings.edit'];

        yield 'preview product draft' => ['POST', '/products/1/preview-draft', $shop, 'products.edit'];
        yield 'create plan' => ['POST', '/membership/plans', $shop, 'products.create'];
        yield 'edit plan' => ['PUT', '/membership/plans/1', $shop, 'products.edit'];
        yield 'delete plan' => ['DELETE', '/membership/plans/1', $shop, 'products.delete'];

        yield 'export customer data' => ['POST', '/settings/export-data', $view, 'settings.edit'];
        yield 'export site data' => ['POST', '/settings/export-site-data', $view, 'settings.edit'];
        yield 'read mail bodies' => ['GET', '/mail/logs', $view, 'settings.edit'];
        yield 'create menu' => ['POST', '/menus', $view, 'settings.edit'];
        yield 'edit menu' => ['PUT', '/menus/1', $view, 'settings.edit'];
        yield 'delete menu' => ['DELETE', '/menus/1', $view, 'settings.edit'];
    }

    /** @param string[] $readOnly */
    #[DataProvider('guardedRoutes')]
    public function testReadPermissionAloneCannotReachTheAction(
        string $method,
        string $path,
        array $readOnly,
        string $needed,
        ?string $bulkAction = null,
    ): void {
        self::assertSame(403, $this->statusFor($method, $path, $readOnly, $bulkAction));
        self::assertSame(200, $this->statusFor($method, $path, [...$readOnly, $needed], $bulkAction));
    }

    public function testBulkDeleteIsNotCoveredByTheEditPermission(): void
    {
        $edit = ['posts.list', 'posts.edit', 'products.list', 'products.edit'];

        foreach (['/bulk/posts', '/bulk/comments', '/bulk/products'] as $path) {
            self::assertSame(403, $this->statusFor('POST', $path, $edit, 'delete'), $path);
        }
    }

    public function testEditFormsCanPreviewWithoutTheCreatePermission(): void
    {
        self::assertSame(200, $this->statusFor('POST', '/pages/preview', ['pages.edit']));
        self::assertSame(200, $this->statusFor('POST', '/pages/preview', ['pages.create']));
        self::assertSame(403, $this->statusFor('POST', '/pages/preview', ['pages.list']));
    }

    public function testBulkGuardIgnoresAMalformedAction(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/bulk/products')
            ->withAttribute('user_role', 'custom')
            ->withAttribute('user_permissions', ['products.list'])
            ->withParsedBody(['action' => ['delete']]);

        self::assertSame(403, $this->app()->handle($request)->getStatusCode());
    }

    public function testContentTypePermissionsOpenTheSharedPostRoutes(): void
    {
        self::assertSame(200, $this->statusFor('GET', '/posts', ['cpt.recipe.list']));
        self::assertSame(403, $this->statusFor('POST', '/posts', ['cpt.recipe.list']));
        self::assertSame(200, $this->statusFor('POST', '/posts', ['cpt.recipe.create']));
        self::assertSame(200, $this->statusFor('PUT', '/posts/1', ['cpt.recipe.edit']));
        self::assertSame(200, $this->statusFor('DELETE', '/posts/1', ['cpt.recipe.delete']));
        self::assertSame(200, $this->statusFor('POST', '/bulk/posts', ['cpt.recipe.publish'], 'publish'));
    }

    public function testSuperAdminPassesEveryGuard(): void
    {
        self::assertSame(200, $this->statusFor('POST', '/bulk/posts', [], 'delete', 'super_admin'));
        self::assertSame(200, $this->statusFor('POST', '/settings/export-site-data', [], null, 'super_admin'));
    }

    public function testSeededEditorKeepsContentManagement(): void
    {
        foreach (self::guardedRoutes() as $name => $route) {
            $isContent = str_starts_with($route[3], 'posts.');
            self::assertSame(
                $isContent ? 200 : 403,
                $this->statusFor($route[0], $route[1], self::EDITOR, $route[4] ?? null, 'editor'),
                $name,
            );
        }
    }

    public function testSeededShopManagerKeepsShopManagement(): void
    {
        foreach (self::guardedRoutes() as $name => $route) {
            $isShop = str_starts_with($route[3], 'products.');
            self::assertSame(
                $isShop ? 200 : 403,
                $this->statusFor($route[0], $route[1], self::SHOP_MANAGER, $route[4] ?? null, 'shop_manager'),
                $name,
            );
        }
    }

    public function testSeededAuthorCanWriteButNotDelete(): void
    {
        foreach (self::guardedRoutes() as $name => $route) {
            self::assertSame(
                in_array($route[3], self::AUTHOR, true) ? 200 : 403,
                $this->statusFor($route[0], $route[1], self::AUTHOR, $route[4] ?? null, 'author'),
                $name,
            );
        }
    }
}
