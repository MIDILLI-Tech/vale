<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditShopFront;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use ValeApp\App\Controllers\Front\CurrencyController;
use ValeApp\Infrastructure\ExchangeRate\ExchangeRateService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;

final class CurrencyControllerAuditTest extends TestCase
{
    private function controller(): CurrencyController
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(static function (string $key, mixed $default = null): mixed {
            return match ($key) {
                'currency'           => 'USD',
                'allowed_currencies' => 'EUR',
                'blocked_currencies' => '',
                'fx_provider'        => 'none',
                default              => $default,
            };
        });

        return new CurrencyController(
            $this->createStub(SessionManager::class),
            $settings,
            new ExchangeRateService($settings),
        );
    }

    public function testSetCurrencyRejectsExternalRefererRedirect(): void
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/set-currency')
            ->withHeader('Referer', 'https://evil.example/phish')
            ->withParsedBody(['currency' => 'EUR']);
        $response = $this->controller()->set($request, (new ResponseFactory())->createResponse());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/', $response->getHeaderLine('Location'));
    }

    public function testSetCurrencyKeepsSameOriginRefererPath(): void
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/set-currency')
            ->withHeader('Referer', 'http://localhost/shop?page=2')
            ->withParsedBody(['currency' => 'EUR']);
        $response = $this->controller()->set($request, (new ResponseFactory())->createResponse());

        self::assertSame('/shop?page=2', $response->getHeaderLine('Location'));
    }
}
