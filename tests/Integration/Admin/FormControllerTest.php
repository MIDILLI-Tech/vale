<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\Admin;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\RequestFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\FormController;
use ValeApp\Application\Consent\CaptchaUsageDetector;
use ValeApp\Application\Consent\CaptchaUsageInterface;
use ValeApp\Application\Form\FormCaptchaService;
use ValeApp\Domain\Form\Entity\Form;
use ValeApp\Domain\Form\Entity\FormSubmission;
use ValeApp\Domain\Form\Repository\FormRepositoryInterface;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Cache\FileCache;
use ValeApp\Infrastructure\Content\SlugService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class FormControllerTest extends TestCase
{
    private $translator;
    private $twig;
    private $forms;
    private $slugService;
    private $session;
    private $settings;
    private $plans;
    private $formCaptcha;
    private $subscribers;
    private $controller;

    /** @var list<string> */
    private array $cacheDirs = [];

    protected function setUp(): void
    {
        $this->translator  = $this->createStub(Translator::class);
        $this->twig        = $this->createStub(Twig::class);
        $this->forms       = $this->createStub(FormRepositoryInterface::class);
        $this->slugService = $this->createStub(SlugService::class);
        $this->session     = $this->createStub(SessionManager::class);
        $this->settings    = $this->createStub(DbalSettingsRepository::class);
        $this->plans       = $this->createStub(PlanRepositoryInterface::class);
        $this->subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $this->formCaptcha = new FormCaptchaService(
            $this->forms,
            $this->settings,
        );

        $this->controller = $this->buildController();
    }

    protected function tearDown(): void
    {
        foreach ($this->cacheDirs as $dir) {
            foreach (glob($dir . '/*.cache') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        parent::tearDown();
    }

    private function buildController(?CaptchaUsageInterface $captchaUsage = null): FormController
    {
        return new FormController(
            $this->translator,
            $this->twig,
            $this->forms,
            $this->slugService,
            $this->session,
            $this->settings,
            $this->plans,
            $this->formCaptcha,
            $this->subscribers,
            $captchaUsage ?? $this->createStub(CaptchaUsageInterface::class),
        );
    }

    public function testIndexRendersTemplate(): void
    {
        $this->twig       = $this->createMock(Twig::class);
        $this->controller = $this->buildController();

        $this->forms->method('findAll')->willReturn([]);
        $this->twig->expects(self::once())->method('render')->with(
            self::anything(),
            'admin/forms/index.twig',
            self::callback(fn ($data) => is_array($data['forms']))
        );

        $request = (new RequestFactory())->createRequest('GET', '/admin/forms');
        $this->controller->index($request, (new ResponseFactory())->createResponse());
    }

    public function testStoreCreatesFormAndRedirects(): void
    {
        $this->forms      = $this->createMock(FormRepositoryInterface::class);
        $this->session    = $this->createMock(SessionManager::class);
        $this->controller = $this->buildController();

        $data    = ['name' => 'Contact Us'];
        $request = (new RequestFactory())->createRequest('POST', '/admin/forms')
            ->withParsedBody($data);

        $this->slugService->method('generate')->willReturn(new Slug('contact-us'));
        $this->forms->expects(self::once())->method('save');
        $this->session->expects(self::once())->method('flash')->with('success', self::anything());

        $response = $this->controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/admin/forms', $response->getHeaderLine('Location'));
    }

    public function testStoreBlockedWhenCaptchaProviderHasNoKeys(): void
    {
        $this->forms      = $this->createMock(FormRepositoryInterface::class);
        $this->session    = $this->createMock(SessionManager::class);
        $this->controller = $this->buildController();

        $this->slugService->method('generate')->willReturn(new Slug('turnstile-form'));
        $this->forms->expects(self::never())->method('save');
        $this->session->expects(self::once())->method('flash')
            ->with('error', self::stringContains('not configured in Security settings'));

        $request = (new RequestFactory())->createRequest('POST', '/admin/forms')
            ->withParsedBody(['name' => 'Turnstile Form', 'captcha_type' => 'turnstile']);

        $response = $this->controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/admin/forms/create', $response->getHeaderLine('Location'));
    }

    public function testStoreAllowedWhenCaptchaProviderKeysExist(): void
    {
        $this->forms      = $this->createMock(FormRepositoryInterface::class);
        $this->session    = $this->createMock(SessionManager::class);
        $this->controller = $this->buildController();

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null) => match ($key) {
                'turnstile_site_key', 'turnstile_secret_key' => 'configured',
                default                                      => $default,
            }
        );
        $this->settings    = $settings;
        $this->formCaptcha = new FormCaptchaService($this->forms, $settings);
        $this->controller  = $this->buildController();

        $this->forms->expects(self::once())->method('save');
        $this->session->expects(self::once())->method('flash')->with('success', self::anything());

        $this->slugService->method('generate')->willReturn(new Slug('turnstile-form'));

        $request = (new RequestFactory())->createRequest('POST', '/admin/forms')
            ->withParsedBody(['name' => 'Turnstile Form', 'captcha_type' => 'turnstile']);

        $response = $this->controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/admin/forms', $response->getHeaderLine('Location'));
    }

    public function testSubmissionsPassFieldLabelsForTheDataPreview(): void
    {
        $form = new Form('Test', new Slug('test'));
        $form->setId(1);
        $form->setFields([
            ['type' => 'email', 'name' => 'email', 'label' => 'E-posta'],
            ['type' => 'text', 'name' => 'name', 'label' => 'Ad Soyad'],
        ]);

        $submission = FormSubmission::fromRow([
            'id'         => 5,
            'form_id'    => 1,
            'data'       => json_encode(['email' => 'a@b.com', 'name' => 'Alice']),
            'ip_address' => null,
            'user_agent' => null,
            'is_read'    => 0,
            'created_at' => '2026-11-20 10:00:00',
        ]);

        $this->forms      = $this->createStub(FormRepositoryInterface::class);
        $this->forms->method('findById')->willReturn($form);
        $this->forms->method('findAllSubmissionsForForms')->willReturn([$submission]);
        $this->twig       = $this->createMock(Twig::class);
        $this->controller = $this->buildController();

        $this->twig->expects(self::once())->method('render')->with(
            self::anything(),
            'admin/forms/submissions.twig',
            self::callback(static fn (array $data): bool => ($data['field_labels'][1]['email'] ?? null) === 'E-posta'
                && ($data['field_labels'][1]['name'] ?? null)                                           === 'Ad Soyad')
        );

        $request = (new RequestFactory())->createRequest('GET', '/admin/forms/1/submissions');
        $this->controller->submissions($request, (new ResponseFactory())->createResponse(), ['id' => '1']);
    }

    public function testDestroyForm(): void
    {
        $this->forms      = $this->createMock(FormRepositoryInterface::class);
        $this->session    = $this->createMock(SessionManager::class);
        $this->controller = $this->buildController();

        $this->forms->expects(self::once())->method('delete')->with(123);
        $this->session->expects(self::once())->method('flash')->with('success', self::anything());

        $request  = (new RequestFactory())->createRequest('DELETE', '/admin/forms/123');
        $response = $this->controller->destroy($request, (new ResponseFactory())->createResponse(), ['id' => '123']);

        self::assertSame(302, $response->getStatusCode());
    }

    public function testCreatePassesSubscriberTagsToView(): void
    {
        $this->twig        = $this->createMock(Twig::class);
        $this->subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $this->subscribers->method('getAllTags')->willReturn(['news', 'vip']);
        $this->controller = $this->buildController();

        $this->twig->expects(self::once())->method('render')->with(
            self::anything(),
            'admin/forms/form.twig',
            self::callback(fn ($data) => ($data['subscriber_tags'] ?? null) === ['news', 'vip'])
        );

        $request = (new RequestFactory())->createRequest('GET', '/admin/forms/create');
        $this->controller->create($request, (new ResponseFactory())->createResponse());
    }

    public function testStoreNormalizesNewsletterSubscribeTags(): void
    {
        $this->forms      = $this->createMock(FormRepositoryInterface::class);
        $this->session    = $this->createMock(SessionManager::class);
        $this->controller = $this->buildController();

        $this->slugService->method('generate')->willReturn(new Slug('nl-form'));
        $this->session->expects(self::once())->method('flash')->with('success', self::anything());

        $saved = null;
        $this->forms->expects(self::once())->method('save')
            ->willReturnCallback(static function (Form $form) use (&$saved): Form {
                $saved = $form;
                return $form;
            });

        $fields = [
            ['type' => 'email', 'label' => 'Email', 'name' => 'email', 'required' => true, 'width' => '100'],
            ['type' => 'text', 'label' => 'Name', 'name' => 'name', 'required' => false, 'width' => '100', 'tags' => ['stale']],
            ['type' => 'newsletter_subscribe', 'label' => 'Subscribe', 'name' => 'sub', 'required' => false, 'width' => '100', 'tags' => [' vip ', '', 'vip', 'news']],
        ];
        $request = (new RequestFactory())->createRequest('POST', '/admin/forms')
            ->withParsedBody(['name' => 'NL Form', 'fields_json' => json_encode($fields)]);

        $response = $this->controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertNotNull($saved);
        $savedFields = $saved->getFields();
        self::assertSame(['vip', 'news'], $savedFields[2]['tags']);
        self::assertArrayNotHasKey('tags', $savedFields[0]);
        self::assertArrayNotHasKey('tags', $savedFields[1]);
    }

    public function testStoreNormalizesConditionalTagRules(): void
    {
        $this->forms      = $this->createMock(FormRepositoryInterface::class);
        $this->session    = $this->createMock(SessionManager::class);
        $this->controller = $this->buildController();

        $this->slugService->method('generate')->willReturn(new Slug('tagged-form'));
        $this->session->expects(self::once())->method('flash')->with('success', self::anything());

        $saved = null;
        $this->forms->expects(self::once())->method('save')
            ->willReturnCallback(static function (Form $form) use (&$saved): Form {
                $saved = $form;
                return $form;
            });

        $fields = [
            ['type' => 'email', 'label' => 'Email', 'name' => 'email', 'required' => true, 'width' => '100'],
            ['type' => 'radio', 'label' => 'I am a', 'name' => 'request_type', 'width' => '100', 'options' => [
                ['value' => 'company', 'title' => ''],
                ['value' => 'individual', 'title' => ''],
            ]],
            ['type' => 'newsletter_subscribe', 'label' => 'Subscribe', 'name' => 'sub', 'width' => '100', 'tags' => ['newsletter'], 'tag_rules' => [
                ['field' => 'request_type', 'operator' => 'equals', 'value' => 'company', 'tags' => [' b2b ', '', 'b2b']],
                ['field' => 'request_type', 'operator' => 'is_not_empty', 'value' => 'ignored', 'tags' => ['engaged']],
                ['field' => 'missing_field', 'operator' => 'equals', 'value' => 'company', 'tags' => ['void']],
                ['field' => 'request_type', 'operator' => 'equals', 'value' => 'company', 'tags' => []],
                ['field' => 'sub', 'operator' => 'checked', 'value' => '', 'tags' => ['self']],
                ['field' => 'request_type', 'operator' => 'equals', 'value' => 'not-an-option', 'tags' => ['void']],
            ]],
            ['type' => 'text', 'label' => 'Notes', 'name' => 'notes', 'width' => '100', 'tag_rules' => [
                ['field' => 'request_type', 'operator' => 'equals', 'value' => 'company', 'tags' => ['stray']],
            ]],
        ];
        $request = (new RequestFactory())->createRequest('POST', '/admin/forms')
            ->withParsedBody(['name' => 'Tagged Form', 'fields_json' => json_encode($fields)]);

        $response = $this->controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertNotNull($saved);
        $savedFields = $saved->getFields();

        self::assertSame(
            [
                ['field' => 'request_type', 'operator' => 'equals', 'value' => 'company', 'tags' => ['b2b']],
                ['field' => 'request_type', 'operator' => 'is_not_empty', 'value' => '', 'tags' => ['engaged']],
            ],
            $savedFields[2]['tag_rules']
        );
        self::assertSame(['newsletter'], $savedFields[2]['tags']);
        self::assertArrayNotHasKey('tag_rules', $savedFields[0]);
        self::assertArrayNotHasKey('tag_rules', $savedFields[3]);
    }

    public function testStoreNormalizesPlaceholderAndOptionTitles(): void
    {
        $this->forms      = $this->createMock(FormRepositoryInterface::class);
        $this->session    = $this->createMock(SessionManager::class);
        $this->controller = $this->buildController();

        $this->slugService->method('generate')->willReturn(new Slug('normalized'));
        $this->session->expects(self::once())->method('flash')->with('success', self::anything());

        $saved = null;
        $this->forms->expects(self::once())->method('save')
            ->willReturnCallback(static function (Form $form) use (&$saved): Form {
                $saved = $form;
                return $form;
            });

        $fields = [
            ['type' => 'text', 'label' => 'Name', 'name' => 'name', 'placeholder' => '  Your name  ', 'width' => '100'],
            ['type' => 'textarea', 'label' => 'Message', 'name' => 'message', 'placeholder' => '   ', 'width' => '100'],
            ['type' => 'select', 'label' => 'Topic', 'name' => 'topic', 'options' => [
                ['value' => 'General', 'title' => ' General inquiries '],
                ['value' => 'Support', 'title' => ''],
                ['value' => ''],
            ], '_optionsText' => 'ignored', '_titlesText' => 'ignored', 'width' => '100'],
            ['type' => 'checkbox', 'label' => 'Extras', 'name' => 'extras', 'options' => ['Gift wrap'], 'width' => '100'],
        ];
        $request = (new RequestFactory())->createRequest('POST', '/admin/forms')
            ->withParsedBody(['name' => 'Normalized', 'fields_json' => json_encode($fields)]);

        $response = $this->controller->store($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertNotNull($saved);
        $savedFields = $saved->getFields();

        self::assertSame('Your name', $savedFields[0]['placeholder']);
        self::assertArrayNotHasKey('placeholder', $savedFields[1]);
        self::assertSame([
            ['value' => 'General', 'title' => 'General inquiries'],
            ['value' => 'Support', 'title' => ''],
        ], $savedFields[2]['options']);
        self::assertArrayNotHasKey('_optionsText', $savedFields[2]);
        self::assertArrayNotHasKey('_titlesText', $savedFields[2]);
        self::assertSame([['value' => 'Gift wrap', 'title' => '']], $savedFields[3]['options']);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function formWriteProvider(): array
    {
        return [
            'store'   => ['store', ['name' => 'New form', 'captcha_type' => 'none']],
            'update'  => ['update', ['name' => 'Contact', 'captcha_type' => 'none']],
            'destroy' => ['destroy', []],
            'clone'   => ['cloneForm', []],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('formWriteProvider')]
    public function testEveryFormWriteInvalidatesTheCaptchaUsageCache(string $action, array $body): void
    {
        $captchaUsage = $this->createMock(CaptchaUsageInterface::class);
        $captchaUsage->expects(self::once())->method('invalidate');

        $form = new Form('Contact', new Slug('contact'));
        $form->setId(3);
        $form->setEnabled(true);

        $this->forms = $this->createStub(FormRepositoryInterface::class);
        $this->forms->method('findById')->willReturn($form);
        $this->slugService->method('generate')->willReturn(new Slug('contact-copy'));
        $this->slugService->method('unique')->willReturn(new Slug('contact'));
        $this->controller = $this->buildController($captchaUsage);

        $request  = (new RequestFactory())->createRequest('POST', '/admin/forms/3')->withParsedBody($body);
        $response = (new ResponseFactory())->createResponse();

        $result = $action === 'store'
            ? $this->controller->store($request, $response)
            : $this->controller->{$action}($request, $response, ['id' => '3']);

        self::assertSame(302, $result->getStatusCode());
    }

    /**
     * Regression: the consent banner offers the captcha category from a cached
     * answer, so saving a form that switches to a provider captcha must drop
     * that answer immediately — without waiting for the TTL or a cache clear.
     */
    public function testSavingAFormRefreshesTheCachedBannerAnswer(): void
    {
        $form = new Form('Contact', new Slug('contact'));
        $form->setId(7);
        $form->setSettings(['captcha' => false, 'captcha_type' => 'none']);
        $form->setEnabled(true);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'turnstile_site_key', 'turnstile_secret_key' => 'configured',
                default                                      => $default,
            },
        );

        $this->forms = $this->createStub(FormRepositoryInterface::class);
        $this->forms->method('findAll')->willReturn([$form]);
        $this->forms->method('findById')->willReturn($form);
        $this->settings    = $settings;
        $this->formCaptcha = new FormCaptchaService($this->forms, $settings);

        $db = $this->createStub(Connection::class);
        $db->method('fetchAllAssociative')->willReturn([]);

        $detector         = new CaptchaUsageDetector($settings, $this->forms, $db, $this->fileCache());
        $this->controller = $this->buildController($detector);

        self::assertFalse(
            $detector->usesProviderCaptcha(),
            'Baseline: the enabled form uses no provider captcha.',
        );

        $request = (new RequestFactory())->createRequest('POST', '/admin/forms/7')
            ->withParsedBody(['name' => 'Contact', 'captcha_type' => 'turnstile', 'enabled' => '1']);
        $response = $this->controller->update($request, (new ResponseFactory())->createResponse(), ['id' => '7']);

        self::assertSame(302, $response->getStatusCode());
        self::assertTrue(
            $detector->usesProviderCaptcha(),
            'The cached negative answer must be dropped when the form starts using Turnstile.',
        );
    }

    private function fileCache(): FileCache
    {
        $dir               = sys_get_temp_dir() . '/vl-form-captcha-' . bin2hex(random_bytes(6));
        $this->cacheDirs[] = $dir;

        return new FileCache($dir);
    }
}
