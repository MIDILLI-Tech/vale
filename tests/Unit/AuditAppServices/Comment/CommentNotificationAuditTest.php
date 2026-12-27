<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Comment;

use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use ValeApp\Application\Comment\Service\CommentNotificationService;
use ValeApp\Application\Mail\MailService;
use ValeApp\Domain\Comment\Entity\Comment;
use ValeApp\Domain\Comment\Repository\CommentRepositoryInterface;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class CommentNotificationAuditTest extends TestCase
{
    public function testReplyToNestedCommentLinksToTheRootCommentPage(): void
    {
        $topLevel = [];
        for ($i = 0; $i < 5; $i++) {
            $comment = new Comment('post', 1, 'User', 'u' . $i . '@example.com', 'body');
            $comment->setId(100 + $i);
            $topLevel[] = $comment;
        }
        $root   = $topLevel[2];
        $nested = new Comment('post', 1, 'Nested', 'nested@example.com', 'body');
        $nested->setId(200);
        $nested->setParentId($root->getId());

        $reply = new Comment('post', 1, 'Reply', 'reply@example.com', 'body');
        $reply->setId(300);
        $reply->setParentId($nested->getId());

        $comments = $this->createStub(CommentRepositoryInterface::class);
        $comments->method('findById')->willReturnCallback(
            static fn (int $id): ?Comment => match ($id) {
                200            => $nested,
                $root->getId() => $root,
                default        => null,
            },
        );
        $comments->method('findTopLevelByEntityPaginated')->willReturn($topLevel);

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $key === 'comments_per_page' ? '2' : $default,
        );

        $mail = new MailService(
            $this->createStub(MailInterface::class),
            $this->createStub(Twig::class),
            $settings,
            $this->createStub(Translator::class),
            $this->createStub(ThemeManager::class),
        );

        $service = new CommentNotificationService(
            $comments,
            $this->createStub(PostRepositoryInterface::class),
            $this->createStub(ProductRepositoryInterface::class),
            $mail,
            $settings,
            $this->createStub(ContentTypeRepositoryInterface::class),
        );

        $method = new \ReflectionMethod(CommentNotificationService::class, 'buildCommentUrl');
        $url    = $method->invoke($service, $reply, 'https://example.test/blog/post');

        self::assertSame('https://example.test/blog/post?cpage=2#comment-300', $url);
    }
}
