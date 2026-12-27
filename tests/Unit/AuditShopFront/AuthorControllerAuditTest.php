<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditShopFront;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use ValeApp\App\Controllers\Front\AuthorController;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

final class AuthorControllerAuditTest extends TestCase
{
    /** @param array<string, mixed> $settings @param array<string, object> $stubs */
    private function makeController(array $settings, array $stubs = [], string $locale = 'en'): AuthorController
    {
        $env = new Environment(new ArrayLoader(['author.twig' => 'Author', 'errors/404.twig' => 'Not found']));
        $env->addGlobal('current_locale', $locale);

        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);
        $twig->method('render')->willReturnCallback(static fn ($response) => $response);

        $settingsRepo = $this->createStub(DbalSettingsRepository::class);
        $map          = $settings + [
            'multi_language_content'          => '0',
            'i18n_display_originals_fallback' => '1',
            'posts_per_page'                  => '10',
            'user_profiles_enabled'           => '1',
            'default_locale'                  => 'en',
        ];
        $settingsRepo->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $map) ? $map[$key] : $default,
        );

        $users = $stubs['users'] ?? $this->createStub(UserRepositoryInterface::class);
        if (!isset($stubs['users'])) {
            $user = new User(new Email('author@example.com'), 'unused', 'Author Name');
            $user->setId(5);
            $users->method('findById')->willReturn($user);
        }

        return new AuthorController(
            $twig,
            $stubs['posts'] ?? $this->createStub(PostRepositoryInterface::class),
            $users,
            $settingsRepo,
        );
    }

    public function testAuthorArchiveAppliesContentLanguageFilter(): void
    {
        $captured = [];
        $posts    = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturnCallback(
            static function (Pagination $pagination, array $filters = []) use (&$captured): array {
                $captured['findAll'] = $filters;
                return [];
            },
        );
        $posts->method('count')->willReturnCallback(
            static function (array $filters = []) use (&$captured): int {
                $captured['count'] = $filters;
                return 0;
            },
        );

        $controller = $this->makeController([
            'multi_language_content'          => '1',
            'i18n_display_originals_fallback' => '1',
        ], ['posts' => $posts], 'tr');

        $controller->show(
            (new ServerRequestFactory())->createServerRequest('GET', '/tr/blog/author/5'),
            (new ResponseFactory())->createResponse(),
            ['id' => '5'],
        );

        self::assertSame('tr', $captured['findAll']['language'] ?? null);
        self::assertTrue($captured['findAll']['language_fallback'] ?? false);
        self::assertSame('tr', $captured['count']['language'] ?? null);
    }

    public function testHugePageNumberDoesNotCrashAuthorArchive(): void
    {
        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturn([]);
        $posts->method('count')->willReturn(0);

        $controller = $this->makeController([], ['posts' => $posts]);
        $request    = (new ServerRequestFactory())
            ->createServerRequest('GET', '/blog/author/5')
            ->withQueryParams(['page' => (string) PHP_INT_MAX]);
        $response = $controller->show($request, (new ResponseFactory())->createResponse(), ['id' => '5']);

        self::assertSame(200, $response->getStatusCode());
    }
}
