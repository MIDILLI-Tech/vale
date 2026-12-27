<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredAuth;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;
use ValeApp\App\Middleware\CartExpireMiddleware;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class CartExpireMiddlewareTest extends TestCase
{
    public function testDeletedProductIsRemovedFromCart(): void
    {
        $session = new class (['lifetime' => 0, 'secure' => false, 'httponly' => true, 'samesite' => 'Lax']) extends SessionManager {
            /** @var array<string, mixed> */
            public array $data = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->data[$key] ?? $default;
            }

            public function set(string $key, mixed $value): void
            {
                $this->data[$key] = $value;
            }

            public function has(string $key): bool
            {
                return isset($this->data[$key]);
            }

            public function flash(string $key, mixed $value = null): mixed
            {
                if (func_num_args() >= 2) {
                    $this->data['flash_' . $key] = $value;
                    return null;
                }
                $current = $this->data['flash_' . $key] ?? null;
                unset($this->data['flash_' . $key]);
                return $current;
            }
        };
        $session->data['cart'] = ['42' => ['qty' => 1, 'custom' => [], 'selected' => []]];

        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findByIds')->willReturn([]);

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(static fn (string $key): string => $key);

        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(200));

        $middleware = new CartExpireMiddleware($products, $session, $translator);
        $middleware->process($this->createStub(ServerRequestInterface::class), $handler);

        self::assertSame([], $session->data['cart'], 'A deleted product must not stay in the cart.');
        self::assertArrayHasKey('flash_error', $session->data);
    }
}
