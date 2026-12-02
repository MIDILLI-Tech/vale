<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Consent;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use ValeApp\Application\Consent\CaptchaUsageDetector;
use ValeApp\Domain\Form\Entity\Form;
use ValeApp\Domain\Form\Repository\FormRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Cache\FileCache;

final class CaptchaUsageDetectorTest extends TestCase
{
    private const USAGE_KEY   = 'consent_captcha_usage';
    private const CONTENT_KEY = 'consent_captcha_content';

    /** @var list<string> */
    private array $cacheDir = [];

    protected function tearDown(): void
    {
        foreach ($this->cacheDir as $dir) {
            foreach (glob($dir . '/*.cache') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        parent::tearDown();
    }

    /**
     * @param array<string, string> $settings
     */
    private function settings(array $settings): SettingsRepositoryInterface
    {
        $repository = $this->createStub(SettingsRepositoryInterface::class);
        $repository->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $settings[$key] ?? $default,
        );

        return $repository;
    }

    /**
     * @param array<string, string> $settings
     * @param Form[]                $forms
     * @param array<int, array<string, string>> $rows
     */
    private function detector(
        array $settings,
        array $forms = [],
        array $rows = [],
        ?CacheInterface $cache = null,
        ?Connection $db = null,
    ): CaptchaUsageDetector {
        $formRepository = $this->createStub(FormRepositoryInterface::class);
        $formRepository->method('findAll')->willReturn($forms);

        if ($db === null) {
            $db = $this->createStub(Connection::class);
            $db->method('fetchAllAssociative')->willReturn($rows);
        }

        return new CaptchaUsageDetector(
            $this->settings($settings),
            $formRepository,
            $db,
            $cache ?? $this->createStub(CacheInterface::class),
        );
    }

    /** @return array<string, string> */
    private function turnstileKeys(): array
    {
        return ['turnstile_site_key' => 'site-key', 'turnstile_secret_key' => 'secret-key'];
    }

    private function form(string $captchaType, bool $enabled = true): Form
    {
        $form = new Form('Contact', new Slug('contact'));
        $form->setSettings(['captcha' => $captchaType !== 'none', 'captcha_type' => $captchaType]);
        $form->setEnabled($enabled);

        return $form;
    }

    public function testKeysWithoutAnyUsageAreNotReported(): void
    {
        $detector = $this->detector($this->turnstileKeys());

        self::assertFalse($detector->usesProviderCaptcha());
    }

    public function testSettingsTypeCountsWhenItsKeysAreConfigured(): void
    {
        $detector = $this->detector($this->turnstileKeys() + ['login_captcha_type' => 'turnstile']);

        self::assertTrue($detector->usesProviderCaptcha());
    }

    public function testSettingsTypeDoesNotCountWithAnotherProvidersKeys(): void
    {
        $detector = $this->detector([
            'hcaptcha_site_key'     => 'site-key',
            'hcaptcha_secret_key'   => 'secret-key',
            'login_captcha_type'    => 'turnstile',
        ]);

        self::assertFalse($detector->usesProviderCaptcha());
    }

    public function testEnabledFormWithAProviderCounts(): void
    {
        $detector = $this->detector($this->turnstileKeys(), [$this->form('turnstile')]);

        self::assertTrue($detector->usesProviderCaptcha());
    }

    public function testDisabledFormDoesNotCount(): void
    {
        $detector = $this->detector($this->turnstileKeys(), [$this->form('turnstile', false)]);

        self::assertFalse($detector->usesProviderCaptcha());
    }

    public function testNewsletterShortcodeInContentCounts(): void
    {
        $detector = $this->detector(
            $this->turnstileKeys(),
            [],
            [['body' => '<p>[newsletter_form captcha="turnstile" tag="news"]</p>']],
        );

        self::assertTrue($detector->usesProviderCaptcha());
    }

    public function testNoConfiguredKeysNeverReachTheContentScan(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('fetchAllAssociative');

        $detector = $this->detector([], [], [], null, $db);

        self::assertFalse($detector->usesProviderCaptcha());
    }

    public function testTheContentScanRunsOncePerCachePeriod(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('fetchAllAssociative')
            ->willReturn([['body' => '<p>No shortcode here.</p>']]);

        $cache    = $this->fileCache();
        $settings = $this->turnstileKeys();

        self::assertFalse($this->detector($settings, [], [], $cache, $db)->usesProviderCaptcha());
        self::assertFalse($this->detector($settings, [], [], $cache, $db)->usesProviderCaptcha());
    }

    public function testSavingCaptchaContentMarksUsageImmediately(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('set')->with(self::USAGE_KEY, true);

        $detector = $this->detector($this->turnstileKeys(), [], [], $cache);
        $detector->noteContent('[newsletter_form captcha="turnstile"]');
    }

    public function testSavingOtherContentClearsTheFlag(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('delete')->with(self::USAGE_KEY);

        $detector = $this->detector($this->turnstileKeys(), [], [], $cache);
        $detector->noteContent('<p>A post without forms.</p>');
    }

    public function testInvalidateDropsBothEntries(): void
    {
        $deleted = [];
        $cache   = $this->createStub(CacheInterface::class);
        $cache->method('delete')->willReturnCallback(
            static function (string $key) use (&$deleted): bool {
                $deleted[] = $key;

                return true;
            },
        );

        $this->detector($this->turnstileKeys(), [], [], $cache)->invalidate();

        self::assertSame([self::USAGE_KEY, self::CONTENT_KEY], $deleted);
    }

    private function fileCache(): FileCache
    {
        $dir              = sys_get_temp_dir() . '/vl-captcha-usage-' . bin2hex(random_bytes(6));
        $this->cacheDir[] = $dir;

        return new FileCache($dir);
    }
}
