<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredApp;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Newsletter\NewsletterService;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\CategoryRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Content\Repository\TagRepositoryInterface;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Mail\ValueObject\MailMessage;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Newsletter\Entity\Campaign;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\CampaignRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;

final class NewsletterLatestPostsCountTest extends TestCase
{
    public function testZeroAndNegativeCountsRenderNoPosts(): void
    {
        $campaigns   = $this->createStub(CampaignRepositoryInterface::class);
        $subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $coupons     = $this->createStub(CouponRepositoryInterface::class);
        $categories  = $this->createStub(CategoryRepositoryInterface::class);
        $tags        = $this->createStub(TagRepositoryInterface::class);
        $media       = $this->createStub(MediaRepositoryInterface::class);

        $post = Post::fromRow([
            'id'     => 1, 'title' => 'Post 1', 'slug' => 'post-1', 'content_type' => 'post', 'author_id' => 1,
            'status' => 'published', 'published_at' => '2023-01-01 09:30:00', 'excerpt' => 'Hello',
        ], [], [], []);

        $calls = [];
        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturnCallback(static function () use (&$calls, $post): array {
            $calls[] = true;

            return [$post];
        });

        $campaign = new Campaign('Test', '[latest_posts count="0"] [latest_posts count="-3"]');
        $campaign->setId(1);

        $subscriber = new Subscriber('test@example.com', 'token');
        $subscriber->setId(1);
        $subscribers->method('findActive')->willReturn([$subscriber]);

        $sent = [];
        $mail = $this->createStub(MailInterface::class);
        $mail->method('sendBatch')->willReturnCallback(static function (array $messages) use (&$sent): void {
            foreach ($messages as $message) {
                $sent[] = $message;
            }
        });
        $mail->method('send')->willReturnCallback(static function (MailMessage $message) use (&$sent): void {
            $sent[] = $message;
        });

        $service = new NewsletterService(
            $mail,
            $campaigns,
            $subscribers,
            $coupons,
            $posts,
            $categories,
            $tags,
            $media,
            'http://localhost',
        );

        $service->sendCampaign($campaign);

        self::assertSame([], $calls, 'A zero or negative latest_posts count must not query posts.');
        self::assertNotEmpty($sent);
        foreach ($sent as $message) {
            self::assertStringNotContainsString('Post 1', $message->htmlBody);
        }
    }
}
