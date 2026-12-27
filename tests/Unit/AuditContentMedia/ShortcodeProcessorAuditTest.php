<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditContentMedia;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Form\FormAccessService;
use ValeApp\Application\Form\FormCaptchaService;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Form\Entity\Form;
use ValeApp\Domain\Form\Repository\FormRepositoryInterface;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Content\ShortcodeProcessor;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\CsrfManager;
use ValeApp\Infrastructure\Session\SessionManager;

final class ShortcodeProcessorAuditTest extends TestCase
{
    private function createSettings(array $map = []): DbalSettingsRepository
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $defaults = [
            'advertisement_enabled'           => '0',
            'advertisement_code'              => '',
            'advertisement_code_limited'      => '',
            'newsletter_enabled'              => '1',
            'form_builder_enabled'            => '1',
            'multi_language_content'          => '0',
            'default_locale'                  => 'en',
            'i18n_display_originals_fallback' => '1',
            'routing_page_prefix'             => '',
            'routing_blog_prefix'             => '/blog',
            'routing_shop_prefix'             => '/shop',
            'active_theme'                    => 'default',
        ];
        $all = array_merge($defaults, $map);
        $settings->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null) => $all[$key] ?? $default,
        );

        return $settings;
    }

    private function createFormAccess(): FormAccessService
    {
        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);
        $subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $subscribers->method('findByUserId')->willReturn(null);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null) => $key === 'membership_enabled' ? '1' : $default,
        );

        return new FormAccessService($session, $subscribers, $settings);
    }

    private function createProcessor(
        ?FormRepositoryInterface $forms = null,
        ?PostRepositoryInterface $posts = null,
        ?ProductRepositoryInterface $products = null,
        ?DbalSettingsRepository $settings = null,
    ): ShortcodeProcessor {
        $settings ??= $this->createSettings();
        $forms    ??= $this->createStub(FormRepositoryInterface::class);

        return new ShortcodeProcessor(
            $forms,
            $this->createStub(CsrfManager::class),
            $this->createStub(SessionManager::class),
            $posts ?? $this->createStub(PostRepositoryInterface::class),
            $this->createStub(MediaRepositoryInterface::class),
            $products ?? $this->createStub(ProductRepositoryInterface::class),
            $settings,
            $this->createFormAccess(),
            new FormCaptchaService($forms, $settings),
        );
    }

    private function makeForm(string $submitLabel): Form
    {
        $form = new Form('Contact', new Slug('contact'));
        $form->setEnabled(true);
        $form->setLanguage('en');
        $form->setFields([
            ['type' => 'text', 'label' => 'Name', 'name' => 'name', 'required' => true, 'width' => '50'],
        ]);
        $form->setSettings(['captcha' => false, 'allow_multiple' => '1']);
        $form->setSubmitLabel($submitLabel);

        return $form;
    }

    public function testRedirectScriptDoesNotBreakOutOfInlineScript(): void
    {
        $processed = $this->createProcessor()->process(
            '[redirect url="</script><script>alert(1)</script>" seconds="5"]'
        );

        self::assertStringNotContainsString('</script><script>alert(1)', $processed);
        self::assertStringContainsString('vl-redirect-box', $processed);
    }

    public function testAdvertisementCodeDollarReferencesAreLiteral(): void
    {
        $adCode    = '<div>Cost $1 at C:\\temp\\x</div>';
        $processor = $this->createProcessor(settings: $this->createSettings([
            'advertisement_enabled' => '1',
            'advertisement_code'    => $adCode,
        ]));

        $processed = $processor->process('[ad]');

        self::assertSame($adCode, trim($processed));
    }

    public function testTocHeadingTextWithDollarReferencesIsPreserved(): void
    {
        $processed = $this->createProcessor()->process('[toc]<h2>Cost $1 and $0</h2>');

        self::assertStringContainsString('Cost $1 and $0</a>', $processed);
    }

    public function testPagesListPageTitleWithDollarReferencesIsPreserved(): void
    {
        $child = new Post('Price $1 and $0', new Slug('price'), 1);
        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findPagesByParent')->willReturn([$child]);
        $posts->method('buildPagePath')->willReturn('price');

        $processed = $this->createProcessor(posts: $posts)->process('[pages]');

        self::assertStringContainsString('Price $1 and $0</a>', $processed);
    }

    public function testTocInjectsAnchorWhenHeadingHasAnotherIdAttribute(): void
    {
        $processed = $this->createProcessor()->process('[toc]<h2 data-id="x">Intro</h2>');

        self::assertStringContainsString('href="#intro"', $processed);
        self::assertMatchesRegularExpression('/<h2\b[^>]*\bid="intro"/', $processed);
    }

    public function testPagesShortcodeWithInvalidParentSlugDoesNotThrow(): void
    {
        $processed = $this->createProcessor()->process('[pages parent="!!!"]');

        self::assertIsString($processed);
        self::assertStringNotContainsString('[pages', $processed);
    }

    public function testNewsletterShortcodeWithInvalidPrivacySlugDoesNotThrow(): void
    {
        $processed = $this->createProcessor()->process('[newsletter_form privacy_page="!!!"]');

        self::assertIsString($processed);
        self::assertStringNotContainsString('[newsletter_form', $processed);
    }

    public function testEmbedShortcodeDoesNotRenderJavascriptUrlAsLink(): void
    {
        $processed = $this->createProcessor()->process('[embed]javascript:alert(1)[/embed]');

        self::assertStringNotContainsString('href="javascript:', $processed);
        self::assertStringContainsString('javascript:alert(1)', $processed);
    }

    public function testCarouselHeightAttributeCannotBreakOutOfStyleAttribute(): void
    {
        $processed = $this->createProcessor()->process(
            '[carousel images="https://example.com/a.jpg" height=\'100px" onmouseover="alert(1)\']'
        );

        self::assertStringNotContainsString('onmouseover="alert(1)', $processed);
        self::assertStringContainsString('vl-carousel', $processed);
    }

    public function testCarouselBackgroundCannotBreakOutOfStyleAttribute(): void
    {
        $processed = $this->createProcessor()->process(
            '[carousel images="https://example.com/a.jpg" bg=\'red" onmouseover="alert(1)\']'
        );

        self::assertStringNotContainsString('onmouseover="alert(1)', $processed);
        self::assertStringContainsString('vl-carousel', $processed);
    }

    public function testCarouselLightboxUrlCannotBreakOutOfAlpineExpression(): void
    {
        $processed = $this->createProcessor()->process(
            '[carousel images="https://example.com/a\'+(alert(1))+\'b.jpg" lightbox="true"]'
        );
        $decoded = html_entity_decode($processed, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        self::assertStringNotContainsString("openLightbox('https://example.com/a'+(alert(1))", $decoded);
    }

    public function testProductEmbedBackgroundCannotBreakOutOfStyleAttribute(): void
    {
        $processed = $this->createProcessor()->process(
            '[product id="99" bg=\'red" onmouseover="alert(1)\']'
        );

        self::assertStringNotContainsString('onmouseover="alert(1)', $processed);
        self::assertStringContainsString('vl-product-embed', $processed);
    }

    public function testCardTextSanitizerStripsEventHandlersAndScriptUrls(): void
    {
        $processed = $this->createProcessor()->process(
            '[card_group][card_item]'
            . '[card_title]<span onclick="alert(1)">Hi</span><a href="javascript:alert(2)">x</a>[/card_title]'
            . '[card_desc]Safe text[/card_desc][/card_item][/card_group]'
        );

        self::assertStringNotContainsString('onclick=', $processed);
        self::assertStringNotContainsString('javascript:', $processed);
        self::assertStringContainsString('Hi', $processed);
    }

    public function testInternalLinkWithApostropheInOldHrefIsReplacedCleanly(): void
    {
        $page = new Post('New Page Title', new Slug('new-page-slug'), 1);
        $page->setContentType('page');
        $page->setStatus('published');

        $posts = $this->createStub(PostRepositoryInterface::class);
        $posts->method('findById')->willReturn($page);
        $posts->method('buildPagePath')->willReturn('new-page-slug');

        $processed = $this->createProcessor(posts: $posts)->process(
            '<p>Check <a href="/old\'s-slug" data-vl-type="page" data-vl-id="10">My Page</a> here.</p>'
        );

        self::assertMatchesRegularExpression('/href="\/new-page-slug"\s/', $processed);
        self::assertStringNotContainsString('s-slug"', $processed);
    }

    public function testCardTextKeepsTextColorAndPhoneLinks(): void
    {
        $processed = $this->createProcessor()->process(
            '[card_group][card_item]'
            . '[card_title]<span style="color: rgb(255, 0, 0)">Red</span>'
            . '<span style="color: red; background: url(//evil.example/x)">Mixed</span>'
            . '<span style="color: expression(alert(1))">Bad</span>[/card_title]'
            . '[card_desc]<a href="tel:+49123">Call</a>[/card_desc][/card_item][/card_group]'
        );

        self::assertStringContainsString('<span style="color: rgb(255, 0, 0)">Red</span>', $processed);
        self::assertStringContainsString('<span style="color: red">Mixed</span>', $processed);
        self::assertStringContainsString('<span>Bad</span>', $processed);
        self::assertStringContainsString('href="tel:+49123"', $processed);
    }
}
