<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredAdmin;

use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\PaymentController;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;

final class PaymentControllerSaveSecurityTest extends TestCase
{
    public function testChangingCredentialsDisablesTheGatewayUntilItIsRetested(): void
    {
        $saved = [
            'paypal_enabled'         => '1',
            'paypal_tested_ok'       => '1',
            'payment_active_gateway' => 'paypal',
            'stripe_enabled'         => '1',
            'paypal_client_id'       => 'old-client',
            'paypal_client_secret'   => 'old-secret',
            'paypal_sandbox'         => '1',
            'paypal_label'           => 'PayPal',
            'paypal_webhook_id'      => '',
        ];

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use (&$saved): mixed {
                return $saved[$key] ?? $default;
            },
        );
        $settings->method('set')->willReturnCallback(
            static function (string $key, mixed $value) use (&$saved): void {
                $saved[$key] = (string) $value;
            },
        );

        $session    = $this->createStub(SessionManager::class);
        $controller = new PaymentController(
            $this->createStub(Twig::class),
            $settings,
            $session,
        );

        $request = $this->createStub(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([
            'provider'      => 'paypal',
            'client_id'     => 'new-client',
            'client_secret' => 'new-secret',
            'sandbox'       => '1',
            'label'         => 'PayPal',
        ]);

        $controller->save($request, new \Slim\Psr7\Response());

        self::assertSame('0', $saved['paypal_tested_ok'] ?? null);
        self::assertSame(
            '0',
            $saved['paypal_enabled'] ?? null,
            'A gateway with changed, untested credentials must not stay enabled.',
        );
        self::assertSame(
            'stripe',
            $saved['payment_active_gateway'] ?? null,
            'The default gateway must fall back to another enabled provider.',
        );
    }

    public function testANewLabelKeepsTheGatewayRunning(): void
    {
        $saved = [
            'mollie_enabled'   => '1',
            'mollie_tested_ok' => '1',
            'mollie_api_key'   => 'live_key',
            'mollie_sandbox'   => '0',
            'mollie_label'     => 'Mollie',
        ];
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use (&$saved): mixed {
                return $saved[$key] ?? $default;
            },
        );
        $settings->method('set')->willReturnCallback(
            static function (string $key, mixed $value) use (&$saved): void {
                $saved[$key] = (string) $value;
            },
        );
        $controller = new PaymentController(
            $this->createStub(Twig::class),
            $settings,
            $this->createStub(SessionManager::class),
        );
        $request = $this->createStub(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn(['provider' => 'mollie', 'label' => 'Pay online']);

        $controller->save($request, new \Slim\Psr7\Response());

        self::assertSame('Pay online', $saved['mollie_label']);
        self::assertSame('1', $saved['mollie_enabled']);
        self::assertSame('1', $saved['mollie_tested_ok']);
    }
}
