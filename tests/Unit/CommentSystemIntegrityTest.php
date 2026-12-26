<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommentSystemIntegrityTest extends TestCase
{
    /** @return array<string, array<string, string>> */
    private static function mediaEmbeds(): array
    {
        $referenceData = require __DIR__ . '/../../config/reference-data.php';

        self::assertIsArray($referenceData);
        self::assertArrayHasKey('media_embeds', $referenceData);
        self::assertIsArray($referenceData['media_embeds']);

        return $referenceData['media_embeds'];
    }

    public function testReferenceDataDeclaresFrameSourcesForExternalCommentSystems(): void
    {
        $embeds = self::mediaEmbeds();

        self::assertArrayHasKey('disqus', $embeds);
        self::assertArrayHasKey('giscus', $embeds);
        self::assertArrayNotHasKey('facebook_comments', $embeds, 'Meta retired the comments plugin in February 2026.');

        self::assertStringContainsString('disqus.com', $embeds['disqus']['frame_src']);
        self::assertStringContainsString('giscus.app', $embeds['giscus']['frame_src']);
    }

    #[DataProvider('commentsPartialProvider')]
    public function testCommentsPartialHandlesEveryCommentSystem(string $path): void
    {
        $content = file_get_contents($path);
        self::assertNotFalse($content);

        $expected = [
            "comment_system == 'disqus'",
            "comment_system == 'giscus'",
            'https://giscus.app/client.js',
        ];

        foreach ($expected as $needle) {
            self::assertStringContainsString($needle, $content, $path . ' is missing: ' . $needle);
        }
    }

    #[DataProvider('commentsPartialProvider')]
    public function testCookieSettingCommentSystemsRequireMarketingConsent(string $path): void
    {
        $content = file_get_contents($path);
        self::assertNotFalse($content);

        self::assertStringContainsString("consent_allowed('marketing')", $content);
        self::assertStringContainsString('data-vl-open-consent', $content);
        self::assertStringContainsString("third_party_comments('Disqus', comments_inner, true)", $content);
        self::assertStringContainsString("third_party_comments('Giscus', comments_inner)", $content);
    }

    /** @return array<string, array{0: string}> */
    public static function commentsPartialProvider(): array
    {
        return [
            'core' => [__DIR__ . '/../../resources/views/partials/comments.twig'],
            'nova' => [__DIR__ . '/../../themes/nova/templates/partials/comments.twig'],
        ];
    }

    public function testNovaPostTemplateRendersTheCommentsPartial(): void
    {
        $content = file_get_contents(__DIR__ . '/../../themes/nova/templates/post.twig');
        self::assertNotFalse($content);

        self::assertStringContainsString("include 'partials/comments.twig'", $content);
    }
}
