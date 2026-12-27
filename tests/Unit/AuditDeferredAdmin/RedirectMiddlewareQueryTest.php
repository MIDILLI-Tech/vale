<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredAdmin;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use ValeApp\App\Middleware\RedirectMiddleware;
use ValeApp\Infrastructure\Content\RedirectService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Translation\Translator;

final class RedirectMiddlewareQueryTest extends TestCase
{
    private RedirectService $redirects;
    private DbalSettingsRepository $settings;
    private Translator $translator;

    protected function setUp(): void
    {
        if (!defined('VL_DB_PREFIX')) {
            define('VL_DB_PREFIX', 'vl_');
        }

        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement(
            'CREATE TABLE vl_redirects (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                old_path VARCHAR(255) NOT NULL,
                new_path VARCHAR(255) NOT NULL,
                is_prefix BOOLEAN NOT NULL DEFAULT 0,
                is_manual BOOLEAN NOT NULL DEFAULT 0,
                created_at DATETIME NULL
            )'
        );

        $this->settings = $this->createStub(DbalSettingsRepository::class);
        $this->settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'auto_redirect_enabled'   => '1',
                'multi_language_content'  => '0',
                default                   => $default,
            },
        );

        $this->translator = $this->createStub(Translator::class);
        $this->translator->method('getSupportedLocales')->willReturn(['en', 'tr']);
        $this->translator->method('getLocale')->willReturn('en');

        $this->redirects = new RedirectService($db, $this->settings);
    }

    protected function tearDown(): void
    {
        foreach ([Translator::class, DbalSettingsRepository::class] as $class) {
            $prop = new \ReflectionProperty($class, 'instance');
            $prop->setValue(null, null);
        }
    }

    public function testQueryStringRedirectFiresEvenWhenTheBasePageWouldReturn200(): void
    {
        $this->redirects->recordRedirect('/shop?category=old-cat', '/shop?category=new-cat', false, true);

        $this->installGlobals();

        $handled  = false;
        $handler  = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(static function () use (&$handled): Response {
            $handled = true;
            return new Response(200);
        });

        $request    = (new ServerRequestFactory())->createServerRequest('GET', '/shop?category=old-cat');
        $middleware = new RedirectMiddleware($this->redirects, $this->translator, $this->settings);

        $response = $middleware->process($request, $handler);

        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/shop?category=new-cat', $response->getHeaderLine('Location'));
        self::assertFalse($handled, 'A matching query-string redirect must redirect before rendering the page.');
    }

    public function testQueryStringRedirectAlsoResolvesOnNotFoundResponses(): void
    {
        $this->redirects->recordRedirect('/old-listing?filter=a', '/new-listing?filter=b', false, true);

        $this->installGlobals();

        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(
            new HttpNotFoundException((new ServerRequestFactory())->createServerRequest('GET', '/old-listing?filter=a'))
        );

        $request    = (new ServerRequestFactory())->createServerRequest('GET', '/old-listing?filter=a');
        $middleware = new RedirectMiddleware($this->redirects, $this->translator, $this->settings);

        $response = $middleware->process($request, $handler);

        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/new-listing?filter=b', $response->getHeaderLine('Location'));
    }

    private function installGlobals(): void
    {
        $translator = new Translator(dirname(__DIR__, 3) . '/resources/lang', 'en');

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnMap([
            ['multi_language_content', '0', '0'],
            ['default_locale', 'en', 'en'],
        ]);

        (new \ReflectionProperty(DbalSettingsRepository::class, 'instance'))->setValue(null, $settings);
        (new \ReflectionProperty(Translator::class, 'instance'))->setValue(null, $translator);
    }

    public function testAQueryDoesNotTriggerThePrefixRuleOfALivePage(): void
    {
        $this->redirects->recordRedirect('/blog', '/news', true);

        self::assertNull($this->redirects->findQueryRedirect('/blog/post', 'utm_source=mail'));
        self::assertNull($this->redirects->findQueryRedirect('/blog', 'page=2'));
        self::assertSame('/news/post', $this->redirects->findRedirect('/blog/post'));
    }
}
