<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\App\Middleware;

use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use ValeApp\App\Middleware\MaintenanceMiddleware;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

final class MaintenanceMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        // An admin session left behind by another test would bypass maintenance.
        $_SESSION = [];
    }

    private function middleware(string $maintenanceMode, ?Twig $twig = null): MaintenanceMiddleware
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'maintenance_mode' ? $maintenanceMode : $default,
        );

        return new MaintenanceMiddleware(
            $settings,
            $twig ?? $this->createStub(Twig::class),
        );
    }

    public function testHealthPathBypassesMaintenanceMode(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())->method('handle')->willReturn(new Response(200));

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/api/v1/health');

        $response = $this->middleware('1')->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testHealthPathBypassesMaintenanceModeUnderSubdirectory(): void
    {
        $previous        = $_ENV['APP_URL'] ?? null;
        $_ENV['APP_URL'] = 'http://localhost/vale';

        try {
            $handler = $this->createMock(RequestHandlerInterface::class);
            $handler->expects(self::once())->method('handle')->willReturn(new Response(200));

            $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/vale/api/v1/health');

            $response = $this->middleware('1')->process($request, $handler);

            self::assertSame(200, $response->getStatusCode());
        } finally {
            if ($previous === null) {
                unset($_ENV['APP_URL']);
            } else {
                $_ENV['APP_URL'] = $previous;
            }
        }
    }

    public function testOtherPathsStillBlockedDuringMaintenance(): void
    {
        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturn(new Response(503));

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::never())->method('handle');

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/some-page');

        $response = $this->middleware('1', $twig)->process($request, $handler);

        self::assertSame(503, $response->getStatusCode());
    }

    public function testHealthPathPassesThroughWhenMaintenanceOff(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())->method('handle')->willReturn(new Response(200));

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/api/v1/health');

        $response = $this->middleware('0')->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUpdateFlagPassesReasonToMaintenancePage(): void
    {
        $root = sys_get_temp_dir() . '/vl_maint_flag_' . bin2hex(random_bytes(5));
        mkdir($root . '/storage/framework', 0777, true);
        file_put_contents(
            $root . '/storage/framework/maintenance.php',
            "<?php return ['active' => true, 'allowed_ips' => ['127.0.0.1'], 'message' => 'Acme Shop is being updated.', 'reason' => 'updating'];\n",
        );

        $captured = null;
        $twig     = $this->createMock(Twig::class);
        $twig->expects(self::once())->method('render')->willReturnCallback(
            static function ($response, string $template, array $data) use (&$captured) {
                $captured = $data;

                return $response->withStatus(503);
            },
        );

        try {
            $settings = $this->createStub(DbalSettingsRepository::class);
            $settings->method('get')->willReturn('0');
            $middleware = new MaintenanceMiddleware($settings, $twig, $root);
            $handler    = $this->createMock(RequestHandlerInterface::class);
            $handler->expects(self::never())->method('handle');
            $request = (new ServerRequestFactory())->createServerRequest(
                'GET',
                'http://localhost/shop',
                ['REMOTE_ADDR' => '203.0.113.7'],
            );

            $response = $middleware->process($request, $handler);

            self::assertSame(503, $response->getStatusCode());
            self::assertSame('updating', $captured['maintenance_reason'] ?? null);
            self::assertSame('Acme Shop is being updated.', $captured['maintenance_mode_message'] ?? null);
        } finally {
            @unlink($root . '/storage/framework/maintenance.php');
            @rmdir($root . '/storage/framework');
            @rmdir($root . '/storage');
            @rmdir($root);
        }
    }
}
