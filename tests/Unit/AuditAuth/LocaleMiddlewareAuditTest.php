<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use ValeApp\App\Middleware\LocaleMiddleware;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Menu\Repository\MenuRepositoryInterface;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class LocaleMiddlewareAuditTest extends TestCase
{
    protected function setUp(): void
    {
        foreach ([Translator::class, DbalSettingsRepository::class] as $class) {
            (new \ReflectionProperty($class, 'instance'))->setValue(null, null);
        }
    }

    protected function tearDown(): void
    {
        foreach ([Translator::class, DbalSettingsRepository::class] as $class) {
            (new \ReflectionProperty($class, 'instance'))->setValue(null, null);
        }
    }

    /**
     * @param array<string, string|null> $settings
     */
    private function middleware(
        array $settings,
        Translator $translator,
        SessionManager $session,
        ?RequestHandlerInterface $handler = null,
    ): LocaleMiddleware {
        $settingsRepo = $this->createStub(DbalSettingsRepository::class);
        $settingsRepo->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $settings) ? $settings[$key] : $default,
        );

        $twig = $this->createStub(Twig::class);
        $env  = $this->createStub(\Twig\Environment::class);
        $twig->method('getEnvironment')->willReturn($env);

        $menus = $this->createStub(MenuRepositoryInterface::class);
        $menus->method('findAllByLocation')->willReturn([]);

        $themeManager = $this->createStub(ThemeManager::class);
        $themeManager->method('getDefinedMenus')->willReturn([]);

        return new LocaleMiddleware(
            $translator,
            $settingsRepo,
            $session,
            $twig,
            $menus,
            $themeManager,
            $this->createStub(UserRepositoryInterface::class),
            $this->createStub(PostRepositoryInterface::class),
        );
    }

    private function passthroughHandler(): RequestHandlerInterface
    {
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(200));

        return $handler;
    }

    public function testLanguageQueryIsNotPersistedWhenMultiLanguageContentIsDisabled(): void
    {
        $translator = $this->createStub(Translator::class);
        $translator->method('getSupportedLocales')->willReturn(['en', 'tr']);
        $translator->method('getLocale')->willReturn('en');

        $session = $this->createMock(SessionManager::class);
        $session->method('get')->willReturn(null);
        $session->expects(self::never())->method('set');

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'http://localhost/some-page')
            ->withQueryParams(['lang' => 'tr']);

        $response = $this->middleware(
            ['multi_language_content' => '0'],
            $translator,
            $session,
        )->process($request, $this->passthroughHandler());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Set-Cookie'));
    }

    public function testVisitorLanguageChoiceSettingDisablesQueryAndCookieDetection(): void
    {
        $translator = $this->createMock(Translator::class);
        $translator->method('getSupportedLocales')->willReturn(['en', 'tr']);
        $translator->method('getLocale')->willReturn('en');
        $translator->expects(self::never())->method('setLocale')->with('tr');

        $session = $this->createMock(SessionManager::class);
        $session->method('get')->willReturn(null);
        $session->method('has')->willReturn(false);
        $session->expects(self::never())->method('set');

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'http://localhost/some-page')
            ->withQueryParams(['lang' => 'tr'])
            ->withCookieParams(['vl_locale' => 'tr']);

        $response = $this->middleware(
            ['multi_language_content' => '1', 'user_language_choice' => '0', 'default_locale' => 'en'],
            $translator,
            $session,
        )->process($request, $this->passthroughHandler());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Set-Cookie'));
    }

    public function testAcceptLanguageRefusedWithZeroQualityIsNotSelected(): void
    {
        $translator = $this->createMock(Translator::class);
        $translator->method('getSupportedLocales')->willReturn(['en', 'tr']);
        $translator->method('getLocale')->willReturn('en');
        $translator->expects(self::never())->method('setLocale')->with('tr');

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);
        $session->method('has')->willReturn(false);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'http://localhost/some-page')
            ->withHeader('Accept-Language', 'tr;q=0');

        $response = $this->middleware(
            ['multi_language_content' => '1', 'default_locale' => 'en'],
            $translator,
            $session,
        )->process($request, $this->passthroughHandler());

        self::assertSame(200, $response->getStatusCode());
    }

    public function testAcceptLanguageAllowsWhitespaceAroundQualityParameter(): void
    {
        $translator = $this->createMock(Translator::class);
        $translator->method('getSupportedLocales')->willReturn(['en', 'tr']);
        $translator->method('getLocale')->willReturn('en');
        $translator->expects(self::once())->method('setLocale')->with('tr');

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);
        $session->method('has')->willReturn(false);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'http://localhost/some-page')
            ->withHeader('Accept-Language', 'tr ; q=0.9, en;q=0.8');

        $response = $this->middleware(
            ['multi_language_content' => '1', 'default_locale' => 'en'],
            $translator,
            $session,
        )->process($request, $this->passthroughHandler());

        self::assertSame(200, $response->getStatusCode());
    }
}
