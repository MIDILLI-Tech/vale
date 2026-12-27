<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAdminCommerce;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\PaymentController;
use ValeApp\App\Controllers\Admin\WithdrawalController;
use ValeApp\Domain\Shop\Entity\WithdrawalRequest;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\WithdrawalRequestRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class WithdrawalAndPaymentAuditTest extends TestCase
{
    public function testSavingStatusOfProcessedWithdrawalKeepsOriginalProcessedAt(): void
    {
        $withdrawal = WithdrawalRequest::fromRow([
            'id'                   => 7,
            'order_number'         => 'ORD-7',
            'customer_email'       => 'customer@example.com',
            'reference'            => 'WD-7',
            'status'               => 'accepted',
            'admin_note'           => 'Old note',
            'processed_at'         => '2026-01-01 10:00:00',
            'created_at'           => '2025-12-30 09:00:00',
        ]);

        $saved    = null;
        $requests = $this->createStub(WithdrawalRequestRepositoryInterface::class);
        $requests->method('findById')->willReturn($withdrawal);
        $requests->method('save')->willReturnCallback(
            static function (WithdrawalRequest $request) use (&$saved): WithdrawalRequest {
                $saved = $request;

                return $request;
            },
        );

        $session = $this->createStub(SessionManager::class);
        $session->method('flash')->willReturn(null);

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(
            static fn (string $key, array $replacements = []): string => strtr($key, $replacements),
        );

        $controller = new WithdrawalController(
            $this->createStub(Twig::class),
            $requests,
            $this->createStub(OrderRepositoryInterface::class),
            $session,
            $translator,
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/admin/withdrawals/7/status')
            ->withParsedBody(['status' => 'accepted', 'admin_note' => 'Updated note']);
        $response = $controller->updateStatus($request, (new ResponseFactory())->createResponse(), ['id' => '7']);

        self::assertSame(302, $response->getStatusCode());
        self::assertInstanceOf(WithdrawalRequest::class, $saved);
        self::assertSame('Updated note', $saved->getAdminNote());
        self::assertSame(
            '2026-01-01 10:00:00',
            $saved->getProcessedAt()?->format('Y-m-d H:i:s'),
            'Re-saving an already processed declaration must not move its processing timestamp.',
        );
    }

    public function testSaveRejectsNonHttpCheckoutComBaseUrl(): void
    {
        $savedSettings = [];
        $settings      = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = '') => $savedSettings[$key] ?? $default,
        );
        $settings->method('set')->willReturnCallback(
            static function (string $key, mixed $value) use (&$savedSettings): void {
                $savedSettings[$key] = (string) $value;
            },
        );

        $sessionData = [];
        $session     = $this->createStub(SessionManager::class);
        $session->method('set')->willReturnCallback(
            static function (string $key, mixed $value) use (&$sessionData): void {
                $sessionData[$key] = $value;
            },
        );

        $controller = new PaymentController(
            $this->createStub(Twig::class),
            $settings,
            $session,
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/admin/payment/save')
            ->withParsedBody([
                'provider'   => 'checkoutcom',
                'secret_key' => 'sk_test_abc',
                'base_url'   => 'file:///etc/passwd',
            ]);
        $response = $controller->save($request, new Response());

        self::assertSame(302, $response->getStatusCode());
        self::assertArrayHasKey('flash_error', $sessionData, 'An unsafe custom Checkout.com base URL must be refused.');
        self::assertArrayNotHasKey('checkoutcom_base_url', $savedSettings);
    }
}
