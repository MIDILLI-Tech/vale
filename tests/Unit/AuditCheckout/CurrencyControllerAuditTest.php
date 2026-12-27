<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCheckout;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use ValeApp\App\Controllers\Front\CurrencyController;
use ValeApp\Infrastructure\ExchangeRate\ExchangeRateService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;

final class CurrencyControllerAuditTest extends TestCase
{
    public function testExternalRefererIsNotUsedAsRedirectTarget(): void
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $default
        );

        $controller = new CurrencyController(
            $this->createStub(SessionManager::class),
            $settings,
            new ExchangeRateService($settings),
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/set-currency')
            ->withHeader('Referer', 'https://evil.example/phish')
            ->withParsedBody(['currency' => '']);

        $response = $controller->set($request, new Response());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/', $response->getHeaderLine('Location'));
    }
}
