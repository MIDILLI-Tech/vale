<?php

declare(strict_types=1);

namespace ValeApp\App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

/**
 * Removes expired products from the cart on every request.
 * Shows a flash message when items are removed.
 */
final class CartExpireMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly SessionManager $session,
        private readonly Translator $translator,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $cart = $this->session->get('cart', []);
        if (empty($cart)) {
            return $handler->handle($request);
        }

        $pIds = [];
        foreach (array_keys($cart) as $key) {
            $pIds[] = (int) explode('_', (string) $key)[0];
        }
        $pIds = array_unique($pIds);

        $loadedProducts = [];
        foreach ($this->products->findByIds(array_values($pIds)) as $p) {
            $loadedProducts[(int) $p->getId()] = $p;
        }

        $cartChanged = false;
        $cartFlash   = [];

        foreach ($cart as $cartKey => $data) {
            $productId = (int) explode('_', (string) $cartKey, 2)[0];
            $product   = $loadedProducts[$productId] ?? null;

            if ($product === null) {
                unset($cart[$cartKey]);
                $cartChanged = true;
                $cartFlash[] = $this->translator->get(
                    'An item in your cart is no longer available and was removed from your cart.'
                );
                continue;
            }

            if ($product->isExpired()) {
                unset($cart[$cartKey]);
                $cartChanged = true;
                $cartFlash[] = $this->translator->get('":name" is no longer available and was removed from your cart.', [':name' => htmlspecialchars($product->getName(), ENT_QUOTES, 'UTF-8')]);
            }
        }

        if ($cartChanged) {
            $this->session->set('cart', $cart);
            // Without this the next session restores the removed items.
            setcookie('vl_cart', $cart === [] ? '' : base64_encode((string) json_encode($cart)), [
                'expires'  => $cart === [] ? time() - 3600 : time() + (7 * 24 * 60 * 60),
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $this->session->flash('error', implode('<br>', $cartFlash));
        }

        return $handler->handle($request);
    }
}
