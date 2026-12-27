<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Comment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Twig\Loader\ArrayLoader;
use ValeApp\Application\Comment\Service\CommentNotificationService;
use ValeApp\Application\Mail\MailService;
use ValeApp\Domain\Comment\Entity\Comment;
use ValeApp\Domain\Comment\Repository\CommentRepositoryInterface;
use ValeApp\Domain\Content\Entity\ContentType;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Mail\ValueObject\MailMessage;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class CommentNotificationServiceTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function entries(): iterable
    {
        yield 'blog post' => ['post', 'post', '/journal/entry'];
        yield 'page' => ['page', 'page', '/parent/entry'];
        yield 'custom type' => ['recipe', 'recipe', '/kitchen/recipe/entry'];
        yield 'product' => ['product', '', '/store/entry'];
    }

    #[DataProvider('entries')]
    public function testTheMailLinksToThePublicAddress(string $entityType, string $contentType, string $path): void
    {
        $parent = new Comment($entityType, 5, 'Ann', 'ann@example.com', 'First');
        $parent->setId(1);
        $parent->setNotifyReplies(true);
        $reply = new Comment($entityType, 5, 'Bob', 'bob@example.com', 'Second');
        $reply->setId(2);
        $reply->setParentId(1);

        $comments = $this->createStub(CommentRepositoryInterface::class);
        $comments->method('findById')->willReturn($parent);
        $comments->method('findTopLevelByEntityPaginated')->willReturn([$parent]);

        $post = $this->createStub(Post::class);
        $post->method('getContentType')->willReturn($contentType);
        $post->method('getTitle')->willReturn('Entry');
        $post->method('getSlug')->willReturn(new Slug('entry'));
        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findById')->willReturn($post);
        $posts->method('buildPagePath')->willReturn('parent/entry');

        $product = $this->createStub(Product::class);
        $product->method('getName')->willReturn('Entry');
        $product->method('getSlug')->willReturn(new Slug('entry'));
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($product);

        $type = $this->createStub(ContentType::class);
        $type->method('getPublicBasePath')->willReturn('/kitchen/recipe');
        $types = $this->createStub(ContentTypeRepositoryInterface::class);
        $types->method('findBySlug')->willReturn($type);

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, $default = null) => match ($key) {
            'routing_blog_prefix' => 'journal',
            'routing_shop_prefix' => '/store/',
            default               => $default,
        });

        $sent   = [];
        $mailer = $this->createStub(MailInterface::class);
        $mailer->method('send')->willReturnCallback(static function (MailMessage $message) use (&$sent): void {
            $sent[] = $message->htmlBody;
        });
        $mail = new MailService(
            $mailer,
            new Twig(new ArrayLoader(['mail/comment-reply.twig' => '{{ entity_url|raw }} {{ comment_url|raw }}'])),
            $settings,
            $this->createStub(Translator::class),
            $this->createStub(ThemeManager::class),
        );

        (new CommentNotificationService($comments, $posts, $products, $mail, $settings, $types))
            ->sendReplyNotification($reply);

        self::assertSame([absolute_url($path) . ' ' . absolute_url($path) . '?cpage=1#comment-2'], $sent);
    }
}
