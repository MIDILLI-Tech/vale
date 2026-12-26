<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Content;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Content\BlogFeedService;
use ValeApp\Application\Form\FormAccessService;
use ValeApp\Application\Form\FormCaptchaService;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Form\Repository\FormRepositoryInterface;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Content\ShortcodeProcessor;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\CsrfManager;
use ValeApp\Infrastructure\Security\Encrypter;
use ValeApp\Infrastructure\Session\SessionManager;

final class BlogFeedServiceTest extends TestCase
{
    /**
     * @param array<string, string> $cache
     */
    private function settingsWithCache(array $cache): DbalSettingsRepository
    {
        $repo = new DbalSettingsRepository(
            $this->createStub(Connection::class),
            $this->createStub(Encrypter::class),
        );

        $reflection = new \ReflectionClass($repo);
        $cacheProp  = $reflection->getProperty('cache');
        $cacheProp->setValue($repo, $cache);

        $loadedProp = $reflection->getProperty('loaded');
        $loadedProp->setValue($repo, true);

        return $repo;
    }

    private function makeShortcodes(
        PostRepositoryInterface $posts,
        MediaRepositoryInterface $media,
        DbalSettingsRepository $settings,
    ): ShortcodeProcessor {
        return new ShortcodeProcessor(
            $this->createStub(FormRepositoryInterface::class),
            $this->createStub(CsrfManager::class),
            $this->createStub(SessionManager::class),
            $posts,
            $media,
            $this->createStub(ProductRepositoryInterface::class),
            $settings,
            new FormAccessService(
                $this->createStub(SessionManager::class),
                $this->createStub(SubscriberRepositoryInterface::class),
                $settings,
            ),
            new FormCaptchaService(
                $this->createStub(FormRepositoryInterface::class),
                $settings,
            ),
        );
    }

    public function testMembersOnlyTextStaysOutOfThePublicFeed(): void
    {
        $settings = $this->settingsWithCache(['listing_teaser_words' => '55']);
        $open     = new Post('Q & A', new Slug('open'), 1);
        $open->setBody('<p>Free text</p>');
        $paid = new Post('Paid', new Slug('paid'), 1);
        $paid->setBody('<p>Secret chapter</p>');
        $paid->setAccessTags(['premium']);

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturn([$open, $paid]);

        $xml = (new BlogFeedService(
            $posts,
            $this->createStub(MediaRepositoryInterface::class),
            'https://example.com',
            'Fish & Chips',
            settings: $settings,
        ))->generateRss();

        self::assertStringContainsString('<title>Q &amp; A</title>', $xml);
        self::assertStringContainsString('<title>Fish &amp; Chips</title>', $xml);
        self::assertStringContainsString('Free text', $xml);
        self::assertStringContainsString('<title>Paid</title>', $xml);
        self::assertStringNotContainsString('Secret chapter', $xml);
    }

    public function testGenerateRssFiltersByLocaleWhenMultiLanguageEnabled(): void
    {
        $settings = $this->settingsWithCache([
            'multi_language_content'          => '1',
            'i18n_display_originals_fallback' => '1',
            'default_locale'                  => 'en',
            'content_languages'               => 'en,tr',
            'routing_blog_prefix'             => '/blog',
        ]);

        $posts = $this->createMock(\ValeApp\Domain\Content\Repository\PostRepositoryInterface::class);
        $posts->expects(self::once())
            ->method('findAll')
            ->with(
                self::isInstanceOf(Pagination::class),
                self::callback(static function (array $filters): bool {
                    return ($filters['status'] ?? null)             === 'published'
                        && ($filters['content_type'] ?? null)       === 'post'
                        && ($filters['language'] ?? null)           === 'tr'
                        && ($filters['language_fallback'] ?? false) === true;
                }),
            )
            ->willReturn([]);

        $media = $this->createStub(MediaRepositoryInterface::class);

        $service = new BlogFeedService($posts, $media, 'http://example.test', 'Blog', settings: $settings);
        $xml     = $service->setLocale('tr')->generateRss();

        self::assertStringContainsString('<language>tr</language>', $xml);
        self::assertStringContainsString('hreflang="en"', $xml);
        self::assertStringContainsString('hreflang="tr"', $xml);
    }

    public function testGenerateRssDoesNotFilterLanguageWhenMultiLanguageDisabled(): void
    {
        $settings = $this->settingsWithCache([
            'multi_language_content' => '0',
            'default_locale'         => 'en',
            'routing_blog_prefix'    => '/blog',
        ]);

        $posts = $this->createMock(\ValeApp\Domain\Content\Repository\PostRepositoryInterface::class);
        $posts->expects(self::once())
            ->method('findAll')
            ->with(
                self::isInstanceOf(Pagination::class),
                self::callback(static function (array $filters): bool {
                    return !array_key_exists('language', $filters);
                }),
            )
            ->willReturn([]);

        $media = $this->createStub(MediaRepositoryInterface::class);

        $service = new BlogFeedService($posts, $media, 'http://example.test', 'Blog', settings: $settings);
        $xml     = $service->setLocale('tr')->generateRss();

        self::assertStringNotContainsString('hreflang=', $xml);
        self::assertStringContainsString('<language>en</language>', $xml);
    }

    public function testGenerateRssSkipsLocaleFilterWhenDisabledForCustomType(): void
    {
        $settings = $this->settingsWithCache([
            'multi_language_content'          => '1',
            'i18n_display_originals_fallback' => '1',
            'default_locale'                  => 'en',
            'content_languages'               => 'en,tr',
            'routing_blog_prefix'             => '/blog',
        ]);

        $posts = $this->createMock(PostRepositoryInterface::class);
        $posts->expects(self::once())
            ->method('findAll')
            ->with(
                self::isInstanceOf(Pagination::class),
                self::callback(static function (array $filters): bool {
                    return ($filters['content_type'] ?? null) === 'portfolio'
                        && !array_key_exists('language', $filters);
                }),
            )
            ->willReturn([]);

        $media = $this->createStub(MediaRepositoryInterface::class);

        $service = new BlogFeedService($posts, $media, 'http://example.test', 'Blog', settings: $settings);
        $xml     = $service
            ->setFeedSlug('portfolio')
            ->setRoutePrefix('/portfolio')
            ->setLocaleFilterEnabled(false)
            ->setLocale('tr')
            ->generateRss();

        self::assertStringNotContainsString('hreflang=', $xml);
        self::assertStringContainsString('<language>en</language>', $xml);
        self::assertStringNotContainsString('[TR]', $xml);
    }

    public function testGenerateRssStripsShortcodesFromBody(): void
    {
        $settings = $this->settingsWithCache([
            'multi_language_content' => '0',
            'default_locale'         => 'en',
            'routing_blog_prefix'    => '/blog',
        ]);

        $post = new Post('Hello world', new Slug('hello-world'), 1);
        $post->publish();
        $post->setBody('<p>Intro</p><p>[form slug="test-en"]</p><p>Outro</p>');

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturn([$post]);

        $media = $this->createStub(MediaRepositoryInterface::class);

        $shortcodes = $this->makeShortcodes($posts, $media, $settings);

        $service = new BlogFeedService($posts, $media, 'http://example.test', 'Blog', settings: $settings, shortcodes: $shortcodes);
        $xml     = $service->generateRss();

        self::assertStringContainsString('<title>Hello world</title>', $xml);
        self::assertStringNotContainsString('[form slug="test-en"]', $xml);
        self::assertStringContainsString('Intro', $xml);
        self::assertStringContainsString('Outro', $xml);
        self::assertStringContainsString('/blog/hello-world', $xml);
    }

    public function testGenerateRssResolvesCustomFieldPlaceholders(): void
    {
        $settings = $this->settingsWithCache([
            'multi_language_content' => '0',
            'default_locale'         => 'en',
            'routing_blog_prefix'    => '/blog',
        ]);

        $post = new Post('Custom item', new Slug('custom-item'), 1);
        $post->publish();
        $post->setBody('<p>Visit {{website}} on {{date}}.</p>');
        $post->setMeta([
            'website' => 'https://example.test/website',
            'date'    => '2026-11-21',
        ]);

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturn([$post]);

        $media = $this->createStub(MediaRepositoryInterface::class);

        $service = new BlogFeedService(
            $posts,
            $media,
            'http://example.test',
            'Blog',
            settings: $settings,
            shortcodes: $this->makeShortcodes($posts, $media, $settings),
        );

        $xml = $service
            ->setFeedSlug('custom-content')
            ->setRoutePrefix('/custom-content')
            ->generateRss();

        self::assertStringContainsString('https://example.test/website', $xml);
        self::assertStringContainsString('2026-11-21', $xml);
        self::assertStringNotContainsString('{{website}}', $xml);
        self::assertStringNotContainsString('{{date}}', $xml);
    }

    public function testGenerateRssPassesTagFilterToRepository(): void
    {
        $settings = $this->settingsWithCache([
            'multi_language_content' => '0',
            'default_locale'         => 'en',
            'routing_blog_prefix'    => '/blog',
        ]);

        $posts = $this->createMock(PostRepositoryInterface::class);
        $posts->expects(self::once())
            ->method('findAll')
            ->with(
                self::isInstanceOf(Pagination::class),
                self::callback(static function (array $filters): bool {
                    return ($filters['status'] ?? null)       === 'published'
                        && ($filters['content_type'] ?? null) === 'post'
                        && ($filters['tag'] ?? null)          === 'php';
                }),
            )
            ->willReturn([]);

        $media = $this->createStub(MediaRepositoryInterface::class);

        $service = new BlogFeedService($posts, $media, 'http://example.test', 'Blog', settings: $settings);
        $service->setTag('php')->generateRss();
    }

    public function testGenerateRssPassesCategoryAndTagFiltersTogether(): void
    {
        $settings = $this->settingsWithCache([
            'multi_language_content' => '0',
            'default_locale'         => 'en',
            'routing_blog_prefix'    => '/blog',
        ]);

        $lookedUp = [];
        $posts    = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturnCallback(
            static function (Pagination $pagination, array $filters) use (&$lookedUp): array {
                $lookedUp[] = $filters;
                return [];
            }
        );

        $media = $this->createStub(MediaRepositoryInterface::class);

        $service = new BlogFeedService($posts, $media, 'http://example.test', 'Blog', settings: $settings);
        $service->setCategory('Vale')->setTag('News')->generateRss();

        self::assertCount(1, $lookedUp);
        self::assertSame('Vale', $lookedUp[0]['category'] ?? null);
        self::assertSame('News', $lookedUp[0]['tag'] ?? null);
    }

    public function testGenerateRssResetsCategoryAndTagStateAfterRun(): void
    {
        $settings = $this->settingsWithCache([
            'multi_language_content' => '0',
            'default_locale'         => 'en',
            'routing_blog_prefix'    => '/blog',
        ]);

        $lookedUp = [];
        $posts    = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturnCallback(
            static function (Pagination $pagination, array $filters) use (&$lookedUp): array {
                $lookedUp[] = $filters;
                return [];
            }
        );

        $media = $this->createStub(MediaRepositoryInterface::class);

        $service = new BlogFeedService($posts, $media, 'http://example.test', 'Blog', settings: $settings);
        $service->setCategory('Vale')->setTag('News')->generateRss();
        $service->generateRss();

        self::assertCount(2, $lookedUp);
        self::assertArrayHasKey('category', $lookedUp[0]);
        self::assertArrayHasKey('tag', $lookedUp[0]);
        self::assertArrayNotHasKey('category', $lookedUp[1]);
        self::assertArrayNotHasKey('tag', $lookedUp[1]);
    }

    public function testGenerateRssRequestsExcludeExpiredAndSkipsExpiredPosts(): void
    {
        $settings = $this->settingsWithCache([
            'multi_language_content' => '0',
            'default_locale'         => 'en',
            'routing_blog_prefix'    => '/blog',
        ]);

        $live = new Post('Live Story', new Slug('live-story'), 1);
        $live->publish();

        $expired = new Post('Expired Story', new Slug('expired-story'), 1);
        $expired->publish();
        $expired->setExpiresAt(new \DateTimeImmutable('-1 hour'));

        $captured = [];
        $posts    = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findAll')->willReturnCallback(
            static function (Pagination $pagination, array $filters) use (&$captured, $live, $expired): array {
                $captured[] = $filters;
                return [$live, $expired];
            }
        );

        $media = $this->createStub(MediaRepositoryInterface::class);

        $service = new BlogFeedService($posts, $media, 'http://example.test', 'Blog', settings: $settings);
        $xml     = $service->generateRss();

        self::assertSame(true, $captured[0]['exclude_expired'] ?? null);
        self::assertStringContainsString('<title>Live Story</title>', $xml);
        self::assertStringNotContainsString('Expired Story', $xml);
        self::assertStringNotContainsString('/blog/expired-story', $xml);
    }
}
