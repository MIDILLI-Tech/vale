<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\CommentController;
use ValeApp\Application\Comment\Service\CommentNotificationService;
use ValeApp\Application\Mail\MailService;
use ValeApp\Domain\Comment\Entity\Comment;
use ValeApp\Domain\Comment\Repository\CommentRepositoryInterface;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Entity\ProductVote;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductVoteRepositoryInterface;
use ValeApp\Infrastructure\Analytics\UserAgentParser;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\IpAnonymizer;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class CommentControllerAuditTest extends TestCase
{
    /** @var list<array{template: string, context: array<string, mixed>}> */
    private array $mailContexts = [];

    /**
     * @param array<string, string|null> $settingsMap
     * @param array<string, mixed>       $sessionMap
     */
    private function controller(
        ?CommentRepositoryInterface $comments = null,
        ?PostRepositoryInterface $posts = null,
        ?ProductRepositoryInterface $products = null,
        ?ProductVoteRepositoryInterface $votes = null,
        array $settingsMap = [],
        array $sessionMap = [],
        ?DbalSettingsRepository $sharedSettings = null,
    ): CommentController {
        $comments ??= $this->createStub(CommentRepositoryInterface::class);
        $posts    ??= $this->createStub(PostRepositoryInterface::class);
        $products ??= $this->createStub(ProductRepositoryInterface::class);
        $votes    ??= $this->createStub(ProductVoteRepositoryInterface::class);

        $settings = $sharedSettings ?? $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $settingsMap) ? $settingsMap[$key] : $default,
        );

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $sessionMap) ? $sessionMap[$key] : $default,
        );
        $session->method('has')->willReturnCallback(static fn (string $key): bool => array_key_exists($key, $sessionMap));
        $session->method('getId')->willReturn((string) ($sessionMap['_id'] ?? 'sess-1'));
        $session->method('flash')->willReturnCallback(static function (string $key, mixed $value = null): void {
        });

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(static fn (string $text): string => $text);
        $translator->method('getLocale')->willReturn('en');

        $env = $this->createStub(\Twig\Environment::class);
        $env->method('render')->willReturnCallback(function (string $template, array $context = []): string {
            $this->mailContexts[] = ['template' => $template, 'context' => $context];
            return '<p>mail</p>';
        });
        $env->method('addGlobal')->willReturn(true);
        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);

        $themeManager = $this->createStub(ThemeManager::class);
        $themeManager->method('getColorVariablesSchema')->willReturn([]);
        $themeManager->method('resolveColorVariables')->willReturn([]);

        $mail = new MailService(
            $this->createStub(MailInterface::class),
            $twig,
            $settings,
            $translator,
            $themeManager,
        );

        $notifications = new CommentNotificationService(
            $comments,
            $posts,
            $products,
            $mail,
            $settings,
            $this->createStub(ContentTypeRepositoryInterface::class),
        );

        return new CommentController(
            $comments,
            $posts,
            $session,
            $translator,
            $settings,
            $this->createStub(OrderRepositoryInterface::class),
            $products,
            $votes,
            new IpAnonymizer(),
            new UserAgentParser(),
            $mail,
            $notifications,
            $this->createStub(ContentTypeRepositoryInterface::class),
        );
    }

    public function testInvalidEntityTypeIsRejectedInsteadOfThrowing(): void
    {
        $controller = $this->controller();
        $request    = (new ServerRequestFactory())
            ->createServerRequest('POST', '/comments')
            ->withParsedBody([
                'entity_type'  => 'not a valid slug!',
                'entity_id'    => '1',
                'content'      => 'Hello',
                'author_name'  => 'Guest',
                'author_email' => 'guest@example.com',
            ]);

        $response = $controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
    }

    public function testReviewWithRatingUpdatesExistingVoteInsteadOfInsertingDuplicate(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(7);
        $product->method('getVoteStatus')->willReturn('enabled');
        $product->method('getCommentStatus')->willReturn('use_global');
        $product->method('getStatus')->willReturn('published');
        $product->method('isExpired')->willReturn(false);

        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($product);

        $existingVote = ProductVote::fromRow([
            'id'         => 55,
            'product_id' => 7,
            'session_id' => 'sess-1',
            'rating'     => 5,
            'user_id'    => null,
            'comment_id' => null,
            'review'     => null,
        ]);

        $savedVote = null;
        $votes     = $this->createMock(ProductVoteRepositoryInterface::class);
        $votes->method('findByProductAndSession')->willReturnCallback(
            static fn (int $productId, string $sessionId): ?ProductVote => $productId === 7 && $sessionId === 'sess-1' ? $existingVote : null,
        );
        $votes->method('findByProductAndUser')->willReturn(null);
        $votes->expects(self::once())->method('save')
            ->willReturnCallback(static function (ProductVote $vote) use (&$savedVote): ProductVote {
                return $savedVote = $vote;
            });

        $comments = $this->createStub(CommentRepositoryInterface::class);
        $comments->method('save')->willReturnCallback(static function (Comment $comment): Comment {
            return $comment->setId(500);
        });

        $controller = $this->controller(
            $comments,
            null,
            $products,
            $votes,
            [
                'review_captcha_type'     => 'none',
                'comment_captcha_type'    => 'none',
                'review_moderation'       => '0',
                'star_rating_enabled'     => '1',
                'product_reviews_enabled' => '1',
                'ip_privacy_mode'         => 'mask',
                'comment_max_depth'       => '2',
                'admin_email'             => '',
                'mail_from_address'       => '',
            ],
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/comments', ['REMOTE_ADDR' => '203.0.113.9'])
            ->withParsedBody([
                'entity_type'  => 'product',
                'entity_id'    => '7',
                'content'      => 'Great product',
                'author_name'  => 'Guest',
                'author_email' => 'guest@example.com',
                'rating'       => '4',
            ]);

        $response = $controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertNotNull($savedVote);
        self::assertSame(55, $savedVote->getId());
        self::assertSame(4, $savedVote->getRating());
        self::assertSame(500, $savedVote->getCommentId());
        self::assertSame('Great product', $savedVote->getReview());
    }

    public function testPostNotificationUsesConfiguredBlogPrefix(): void
    {
        $post = new Post('Hello World', new Slug('hello-world'), 1);
        $post->setId(9);
        $post->setStatus('published');

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findById')->willReturn($post);

        $comments = $this->createStub(CommentRepositoryInterface::class);
        $comments->method('save')->willReturnCallback(static fn (Comment $comment): Comment => $comment->setId(501));

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'comment_system', 'comment_moderation' => 'local',
                'routing_blog_prefix'                  => '/yazilar',
                'admin_email'                          => 'admin@example.com',
                'ip_privacy_mode'                      => 'mask',
                default                                => $default,
            },
        );

        $controller = $this->controller($comments, $posts, null, null, [
            'comment_system'       => 'local',
            'comment_moderation'   => '0',
            'comment_captcha_type' => 'none',
            'comments_enabled'     => '1',
            'routing_blog_prefix'  => '/yazilar',
            'admin_email'          => 'admin@example.com',
            'ip_privacy_mode'      => 'mask',
            'comment_max_depth'    => '2',
        ], [], $settings);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/comments', ['REMOTE_ADDR' => '203.0.113.9'])
            ->withParsedBody([
                'entity_type'  => 'post',
                'entity_id'    => '9',
                'content'      => 'Nice post',
                'author_name'  => 'Guest',
                'author_email' => 'guest@example.com',
            ]);

        $controller->store($request, (new ResponseFactory())->createResponse());

        $entityUrl = null;
        foreach ($this->mailContexts as $mail) {
            if ($mail['template'] === 'mail/comment-notification-admin.twig') {
                $entityUrl = $mail['context']['entity_url'] ?? null;
            }
        }

        self::assertIsString($entityUrl);
        self::assertStringContainsString('/yazilar/hello-world', $entityUrl);
    }

    public function testProductNotificationUsesConfiguredShopPrefix(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(7);
        $product->method('getVoteStatus')->willReturn('disabled');
        $product->method('getCommentStatus')->willReturn('use_global');
        $product->method('getStatus')->willReturn('published');
        $product->method('isExpired')->willReturn(false);
        $product->method('getName')->willReturn('Widget');
        $product->method('getSlug')->willReturn(new Slug('widget'));

        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($product);

        $comments = $this->createStub(CommentRepositoryInterface::class);
        $comments->method('save')->willReturnCallback(static fn (Comment $comment): Comment => $comment->setId(502));

        $controller = $this->controller($comments, null, $products, null, [
            'review_moderation'       => '0',
            'review_captcha_type'     => 'none',
            'comment_captcha_type'    => 'none',
            'product_reviews_enabled' => '1',
            'routing_shop_prefix'     => '/magaza',
            'admin_email'             => 'admin@example.com',
            'ip_privacy_mode'         => 'mask',
            'comment_max_depth'       => '2',
        ]);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/comments', ['REMOTE_ADDR' => '203.0.113.9'])
            ->withParsedBody([
                'entity_type'  => 'product',
                'entity_id'    => '7',
                'content'      => 'Lovely',
                'author_name'  => 'Guest',
                'author_email' => 'guest@example.com',
                'rating'       => '5',
            ]);

        $controller->store($request, (new ResponseFactory())->createResponse());

        $entityUrl = null;
        foreach ($this->mailContexts as $mail) {
            if ($mail['template'] === 'mail/review-notification-admin.twig') {
                $entityUrl = $mail['context']['entity_url'] ?? null;
            }
        }

        self::assertIsString($entityUrl);
        self::assertStringContainsString('/magaza/widget', $entityUrl);
    }
}
