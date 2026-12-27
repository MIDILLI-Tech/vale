<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredFront;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use ValeApp\App\Controllers\Front\AuthorController;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

final class AuthorControllerEnumerationTest extends TestCase
{
    public function testAuthorWithoutPublishedPostsReturns404(): void
    {
        $env = new Environment(new ArrayLoader(['author.twig' => 'Author', 'errors/404.twig' => 'Not found']));
        $env->addGlobal('current_locale', 'en');

        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);
        $twig->method('render')->willReturnCallback(static fn ($response) => $response);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'multi_language_content' => '0',
                'posts_per_page'         => '10',
                default                  => $default,
            },
        );

        $author = new User(new Email('author@example.com'), 'unused', 'Author Name');
        $author->setId(5);
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findById')->willReturn($author);

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturn([]);
        $posts->method('count')->willReturn(0);

        $controller = new AuthorController($twig, $posts, $users, $settings);
        $response   = $controller->show(
            (new ServerRequestFactory())->createServerRequest('GET', '/blog/author/5'),
            (new ResponseFactory())->createResponse(),
            ['id' => '5'],
        );

        self::assertSame(404, $response->getStatusCode());
    }
}
