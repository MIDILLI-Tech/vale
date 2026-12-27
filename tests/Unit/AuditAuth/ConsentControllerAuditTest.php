<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAuth;

use ErrorException;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use ValeApp\App\Controllers\Front\ConsentController;
use ValeApp\Application\Consent\ConsentService;
use ValeApp\Domain\Consent\Repository\ConsentRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Infrastructure\Security\CsrfManager;
use ValeApp\Infrastructure\Session\SessionManager;

final class ConsentControllerAuditTest extends TestCase
{
    public function testNonStringConsentPayloadDoesNotTriggerArrayToStringWarnings(): void
    {
        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'consent_enabled' ? '1' : $default,
        );

        $repository = $this->createStub(ConsentRepositoryInterface::class);

        $consent = new ConsentService($settings, $repository, [
            'cookie_name'     => 'vl_consent_test',
            'cookie_lifetime' => 3600,
            'categories'      => [
                'necessary' => ['required' => true],
                'analytics' => ['required' => false],
                'marketing' => ['required' => false],
            ],
        ]);

        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturn(null);

        $csrf       = new CsrfManager($session, ['token_name' => '_csrf_token', 'header_name' => 'X-CSRF-Token']);
        $controller = new ConsentController($consent, $session, $csrf);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/consent')
            ->withParsedBody([
                'categories' => [['nested']],
                'revoke'     => ['nested'],
            ]);

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });

        try {
            $response = $controller->store($request, (new ResponseFactory())->createResponse());
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertTrue($body['ok']);
        self::assertSame(['necessary'], $body['categories']);
    }
}
