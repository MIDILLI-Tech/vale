<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use ValeApp\App\Middleware\TwoFactorForcedMiddleware;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;

final class TwoFactorForcedMiddlewareAuditTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testWizardEndpointIsAllowedUnderSubdirectoryInstall(): void
    {
        $previous        = $_ENV['APP_URL'] ?? null;
        $_ENV['APP_URL'] = 'http://example.com/vale';
        putenv('APP_URL=http://example.com/vale');

        try {
            $settings = $this->createStub(DbalSettingsRepository::class);
            $settings->method('get')->willReturnCallback(
                static function (string $key, mixed $default = null): mixed {
                    return match ($key) {
                        'content_languages'      => 'en',
                        'routing_account_prefix' => '/account',
                        'routing_logout_prefix'  => '/logout',
                        default                  => $default,
                    };
                },
            );

            $session = $this->createStub(SessionManager::class);
            $session->method('get')->willReturnCallback(
                static fn (string $key, mixed $default = null): mixed => $key === 'two_factor_pending' ? true : $default,
            );

            $handler = $this->createMock(RequestHandlerInterface::class);
            $handler->expects(self::once())->method('handle')->willReturn(new Response(200));

            $request = (new ServerRequestFactory())
                ->createServerRequest('POST', 'http://example.com/vale/account/two-factor/enable');

            $response = (new TwoFactorForcedMiddleware($session, $settings, $this->createStub(Connection::class)))->process($request, $handler);

            self::assertSame(200, $response->getStatusCode());
        } finally {
            if ($previous === null) {
                unset($_ENV['APP_URL']);
                putenv('APP_URL');
            } else {
                $_ENV['APP_URL'] = $previous;
                putenv('APP_URL=' . $previous);
            }
        }
    }
}
