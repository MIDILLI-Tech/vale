<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCheckout;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\CheckoutController;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Form\Entity\Form;
use ValeApp\Domain\Form\Repository\FormRepositoryInterface;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Mail\ValueObject\MailMessage;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Repository\WebhookRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\Repository\CountryTaxRateRepositoryInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Infrastructure\ExchangeRate\ExchangeRateService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class CheckoutAuditTest extends TestCase
{
    /** @param array<string, string> $values */
    private function settings(array $values = []): DbalSettingsRepository
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static function (string $key, ?string $default = null) use ($values): ?string {
                return array_key_exists($key, $values) ? $values[$key] : $default;
            }
        );

        return $settings;
    }

    /** @param array<string, mixed> $values */
    private function session(array $values = []): SessionManager
    {
        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($values): mixed {
                return array_key_exists($key, $values) ? $values[$key] : $default;
            }
        );

        return $session;
    }

    /** @param array{template?: string, data?: array<string, mixed>, status?: int}|null $rendered */
    private function capturingTwig(?array &$rendered, ?array &$envContexts = null): Twig
    {
        $env = $this->createStub(\Twig\Environment::class);
        $env->method('render')->willReturnCallback(
            static function (string $template, array $context = []) use (&$envContexts): string {
                $envContexts[] = ['template' => $template, 'context' => $context];
                return '';
            }
        );

        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($env);
        $twig->method('render')->willReturnCallback(
            static function ($response, string $template, array $data = []) use (&$rendered) {
                $rendered = [
                    'template' => $template,
                    'data'     => $data,
                    'status'   => $response->getStatusCode(),
                ];
                return $response;
            }
        );

        return $twig;
    }

    private function defaultTranslator(?array &$calls = null): Translator
    {
        $translator = $this->createStub(Translator::class);
        $translator->method('getLocale')->willReturn('en');
        $translator->method('get')->willReturnCallback(
            static function (string $key, array $replacements = [], ?string $locale = null) use (&$calls): string {
                if ($calls !== null) {
                    $calls[] = [$key, $replacements, $locale];
                }
                return strtr($key, array_map(static fn ($v): string => (string) $v, $replacements));
            }
        );

        return $translator;
    }

    private function productStub(bool $digital, float $price = 10.0, ?string $shippingClass = null): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(1);
        $product->method('getName')->willReturn($digital ? 'Digital Item' : 'Physical Item');
        $product->method('getStatus')->willReturn('published');
        $product->method('getEffectivePrice')->willReturn($price);
        $product->method('isDigital')->willReturn($digital);
        $product->method('getShippingClass')->willReturn($shippingClass ?? ($digital ? 'digital' : 'use_global'));
        $product->method('getShippingCountryOverrides')->willReturn([]);
        $product->method('getVatCountryOverrides')->willReturn([]);
        $product->method('getVatMode')->willReturn('use_global');
        $product->method('getVatRate')->willReturn(null);
        $product->method('getAccessTags')->willReturn([]);
        $product->method('getCategoryIds')->willReturn([]);
        $product->method('getWeight')->willReturn(0.0);
        $product->method('getShippingCost')->willReturn(0.0);
        $product->method('getRefundMode')->willReturn('use_global');
        $product->method('isInStock')->willReturn(true);
        $product->method('isExpired')->willReturn(false);
        $product->method('isStockTracked')->willReturn(false);
        $product->method('getStockQuantity')->willReturn(0);
        $product->method('getStockStatus')->willReturn('in_stock');

        return $product;
    }

    /** @param array<string, mixed> $overrides */
    private function makeController(array $overrides = []): CheckoutController
    {
        $twig       = $overrides['twig']       ?? $this->capturingTwig($unused);
        $translator = $overrides['translator'] ?? $this->defaultTranslator();

        return new CheckoutController(
            twig: $twig,
            products: $overrides['products']               ?? $this->createStub(ProductRepositoryInterface::class),
            orders: $overrides['orders']                   ?? $this->createStub(OrderRepositoryInterface::class),
            session: $overrides['session']                 ?? $this->session(),
            settings: $overrides['settings']               ?? $this->settings(),
            forms: $overrides['forms']                     ?? $this->createStub(FormRepositoryInterface::class),
            coupons: $overrides['coupons']                 ?? $this->createStub(CouponRepositoryInterface::class),
            countryTaxRates: $overrides['countryTaxRates'] ?? $this->createStub(CountryTaxRateRepositoryInterface::class),
            events: $overrides['events']                   ?? $this->createStub(EventDispatcherInterface::class),
            webhookService: new OutboundWebhookService($this->createStub(WebhookRepositoryInterface::class)),
            gateways: $overrides['gateways']           ?? [],
            mail: $overrides['mail']                   ?? null,
            orderLogs: $overrides['orderLogs']         ?? null,
            exchangeRates: $overrides['exchangeRates'] ?? null,
            downloadRepo: $overrides['downloadRepo']   ?? null,
            translator: $translator,
            db: $overrides['db']                                   ?? null,
            abandonedCart: $overrides['abandonedCart']             ?? null,
            bankTransferDetails: $overrides['bankTransferDetails'] ?? null,
            couponValidator: $overrides['couponValidator']         ?? null,
            deliveryEstimate: $overrides['deliveryEstimate']       ?? null,
            encrypter: $overrides['encrypter']                     ?? null,
            b2b: $overrides['b2b']                                 ?? null,
        );
    }

    /** @return array<string, mixed> */
    private function billingBody(array $overrides = []): array
    {
        return $overrides + [
            'first_name'      => 'Ada',
            'last_name'       => 'Lovelace',
            'email'           => 'ada@example.com',
            'phone'           => '555-0100',
            'country'         => 'US',
            'address'         => '1 Main St',
            'city'            => 'Boston',
            'state'           => 'MA',
            'postcode'        => '02110',
            'same_as_billing' => '1',
        ];
    }

    /** @param array<string, mixed> $props */
    private function reflectionController(array $props): CheckoutController
    {
        $reflection = new \ReflectionClass(CheckoutController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        foreach ($props as $property => $value) {
            $prop = $reflection->getProperty($property);
            $prop->setValue($controller, $value);
        }

        return $controller;
    }

    public function testGuestImmediateReturnWithOrderParamShowsOrderInsteadOfEmailVerification(): void
    {
        $order = new Order('ORD-GUEST1', ['email' => 'guest@example.com']);
        $order->setPaymentMethod('banktransfer');
        $order->setStatus('pending');
        $order->setTotal(12.0);

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('findByOrderNumber')->willReturn($order);

        $rendered   = null;
        $twig       = $this->capturingTwig($rendered);
        $controller = $this->makeController([
            'twig'    => $twig,
            'orders'  => $orders,
            'session' => $this->session(['pending_order_number' => 'ORD-GUEST1']),
        ]);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/checkout/success')
            ->withQueryParams(['order' => 'ORD-GUEST1']);

        $controller->success($request, new Response());

        self::assertSame('shop/order-success.twig', $rendered['template'] ?? null);
    }

    public function testCustomCheckoutCheckboxArraysAreNotDropped(): void
    {
        $form = new Form('Checkout', new Slug('checkout'));
        $form->setId(5);
        $form->setEnabled(true);
        $form->setFields([
            [
                'name'     => 'extras',
                'label'    => 'Extras',
                'type'     => 'checkbox',
                'required' => true,
                'options'  => ['a', 'b'],
            ],
        ]);

        $forms = $this->createStub(FormRepositoryInterface::class);
        $forms->method('findById')->willReturn($form);

        $product  = $this->productStub(true);
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($product);

        $rendered   = null;
        $twig       = $this->capturingTwig($rendered);
        $controller = $this->makeController([
            'twig'     => $twig,
            'products' => $products,
            'forms'    => $forms,
            'session'  => $this->session(['cart' => ['1' => ['qty' => 1]]]),
            'settings' => $this->settings(['checkout_form_id' => '5']),
        ]);

        $body    = $this->billingBody(['first_name' => '', 'extras' => ['a', 'b']]);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/checkout')
            ->withParsedBody($body);

        $controller->process($request, new Response());

        $errors = $rendered['data']['errors'] ?? [];
        self::assertArrayHasKey('first_name', $errors);
        self::assertArrayNotHasKey('extras', $errors);
    }

    public function testPhysicalCheckoutRejectsBlockedBillingCountry(): void
    {
        $product  = $this->productStub(false);
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($product);

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('generateOrderNumber')->willReturn('ORD-BILLING');

        $rendered = null;
        $twig     = $this->capturingTwig($rendered);

        $controller = $this->makeController([
            'twig'     => $twig,
            'products' => $products,
            'orders'   => $orders,
            'session'  => $this->session(['cart' => ['1' => ['qty' => 1]]]),
            'settings' => $this->settings([
                'shipping_enabled'           => '1',
                'shipping_countries'         => 'US',
                'shipping_flat_rate'         => '5',
                'shop_country'               => 'US',
                'checkout_blocked_countries' => 'DE',
            ]),
        ]);

        $body = $this->billingBody([
            'country'          => 'DE',
            'same_as_billing'  => '0',
            'shipping_country' => 'US',
        ]);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/checkout')
            ->withParsedBody($body);

        $response = $controller->process($request, new Response());

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(
            'We do not sell to your country you selected.',
            $rendered['data']['errors']['country'] ?? null,
        );
    }

    public function testCountryIntersectionIsEmptyWhenShippingAllowsOnlyBlockedCheckoutCountry(): void
    {
        $product    = $this->productStub(false);
        $controller = $this->reflectionController([
            'settings' => $this->settings([
                'shipping_enabled'           => '1',
                'shop_country'               => '',
                'shipping_countries'         => 'US',
                'checkout_blocked_countries' => 'US',
            ]),
        ]);

        $method = (new \ReflectionClass(CheckoutController::class))->getMethod('resolveCheckoutCountries');
        $items  = [['product' => $product, 'qty' => 1, 'price' => 10.0]];

        self::assertSame([], $method->invoke($controller, $items, true));
    }

    public function testPhysicalVariationOfDigitalParentRequiresShippingRules(): void
    {
        $product    = $this->productStub(true);
        $controller = $this->reflectionController([
            'settings' => $this->settings([
                'shipping_enabled' => '0',
                'shop_country'     => 'US',
            ]),
        ]);

        $method = (new \ReflectionClass(CheckoutController::class))->getMethod('resolveCheckoutCountries');
        $items  = [[
            'product'        => $product,
            'variation_row'  => ['id' => 9, 'download_mode' => 'physical', 'shipping_class' => 'use_parent'],
            'qty'            => 1,
            'price'          => 10.0,
        ]];

        self::assertSame([], $method->invoke($controller, $items, true));
    }

    public function testPhysicalVariationDoesNotInheritDigitalShippingClass(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getShippingCountryOverrides')->willReturn([]);
        $product->method('getShippingClass')->willReturn('digital');
        $product->method('getShippingCost')->willReturn(null);

        $controller = $this->reflectionController(['settings' => $this->settings()]);
        $method     = (new \ReflectionClass(CheckoutController::class))->getMethod('resolveEffectiveShipping');

        [$class, $cost] = $method->invoke($controller, [
            'product'       => $product,
            'qty'           => 1,
            'price'         => 10.0,
            'variation_row' => ['id' => 9, 'download_mode' => 'physical', 'shipping_class' => 'use_parent'],
        ], 'US');

        self::assertSame('use_global', $class);
        self::assertSame(0.0, $cost);
    }

    public function testQuoteReportsShippingRestrictionErrorForPhysicalCart(): void
    {
        $product  = $this->productStub(false);
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($product);

        $payload = null;
        $stream  = $this->createStub(\Psr\Http\Message\StreamInterface::class);
        $stream->method('write')->willReturnCallback(static function (string $json) use (&$payload): int {
            $payload = json_decode($json, true);
            return strlen($json);
        });
        $response = $this->createStub(\Psr\Http\Message\ResponseInterface::class);
        $response->method('getBody')->willReturn($stream);
        $response->method('withHeader')->willReturnSelf();
        $response->method('withStatus')->willReturnSelf();

        $requestBody = $this->createStub(\Psr\Http\Message\StreamInterface::class);
        $requestBody->method('__toString')->willReturn((string) json_encode([
            'country'          => 'DE',
            'shipping_country' => 'DE',
        ]));
        $request = $this->createStub(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getBody')->willReturn($requestBody);

        $controller = $this->reflectionController([
            'settings'        => $this->settings([
                'shipping_enabled'   => '1',
                'shipping_countries' => 'US',
                'shop_country'       => 'US',
                'shipping_flat_rate' => '5',
            ]),
            'session'          => $this->session(['cart' => ['1' => ['qty' => 1]]]),
            'products'         => $products,
            'translator'       => $this->defaultTranslator(),
            'countryTaxRates'  => $this->createStub(CountryTaxRateRepositoryInterface::class),
            'exchangeRates'    => null,
            'cachedFxRate'     => null,
            'deliveryEstimate' => null,
            'couponValidator'  => null,
            'abandonedCart'    => null,
            'b2b'              => null,
        ]);

        $controller->quote($request, $response);

        self::assertSame('We do not sell to your country you selected.', $payload['shipping_error'] ?? null);
    }

    public function testProductVatCountryOverrideUseGlobalUsesGlobalRate(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getVatCountryOverrides')->willReturn(['DE' => ['mode' => 'use_global']]);
        $product->method('getVatMode')->willReturn('custom');
        $product->method('getVatRate')->willReturn(7.0);

        $controller = $this->reflectionController([
            'settings'              => $this->settings(),
            'activeBillingCountry'  => 'DE',
        ]);
        $method = (new \ReflectionClass(CheckoutController::class))->getMethod('resolveItemVatRate');

        $rate = $method->invoke($controller, [
            'product'       => $product,
            'variation_row' => null,
        ], [
            'regime'       => 'normal_vat',
            'rate'         => 19.0,
            'zero_reason'  => '',
            'display_mode' => 'incl_and_breakdown',
        ]);

        self::assertSame(19.0, $rate);
    }

    public function testUnpaidOnHoldOrderIsNotRefundRequestEligible(): void
    {
        $order = new Order('ORD-ONHOLD', ['email' => 'ada@example.com']);
        $order->setStatus('on-hold');
        $order->setCreatedAt(new \DateTimeImmutable());
        $order->setItems([['product_id' => 1, 'name' => 'Item', 'qty' => 1, 'price' => 10.0]]);

        $paid = new Order('ORD-PAID', ['email' => 'ada@example.com']);
        $paid->setStatus('processing');
        $paid->setCreatedAt(new \DateTimeImmutable());
        $paid->setPaidAt(new \DateTimeImmutable());
        $paid->setItems([['product_id' => 1, 'name' => 'Item', 'qty' => 1, 'price' => 10.0]]);

        $controller = $this->makeController([
            'settings' => $this->settings(['refunds_enabled' => '1']),
        ]);
        $method = (new \ReflectionClass(CheckoutController::class))->getMethod('isRefundRequestEligible');

        self::assertFalse($method->invoke($controller, $order));
        self::assertTrue($method->invoke($controller, $paid));
    }

    public function testPaymentPageRejectsStaleClientSecretForAnotherOrder(): void
    {
        $order = new Order('ORD-NEW', ['email' => 'ada@example.com']);
        $order->setStatus('pending');
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('findById')->willReturn($order);

        $rendered   = null;
        $twig       = $this->capturingTwig($rendered);
        $controller = $this->makeController([
            'twig'    => $twig,
            'orders'  => $orders,
            'session' => $this->session([
                'pending_order_id'      => 5,
                'stripe_client_secret'  => 'cs_stale_secret',
                'pending_payment_order' => 'ORD-OLD',
            ]),
        ]);

        $response = $controller->payment(
            (new ServerRequestFactory())->createServerRequest('GET', '/checkout/payment'),
            new Response(),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/checkout', $response->getHeaderLine('Location'));
        self::assertNull($rendered);
    }

    public function testSelectedCurrencyWithoutExchangeRateFallsBackToDefault(): void
    {
        $settings = $this->settings([
            'currency'           => 'USD',
            'allowed_currencies' => 'EUR',
            'fx_provider'        => 'none',
        ]);
        $controller = $this->reflectionController([
            'settings'       => $settings,
            'session'        => $this->session(['selected_currency' => 'EUR']),
            'exchangeRates'  => new ExchangeRateService($settings),
        ]);
        $method = (new \ReflectionClass(CheckoutController::class))->getMethod('activeOrderCurrency');

        self::assertSame('USD', $method->invoke($controller));
    }

    /** @param array<int, array{0:string,1:array<string,mixed>,2:?string}> $calls */
    private function makeMailController(array &$calls, array &$contexts): CheckoutController
    {
        $settings = $this->settings([
            'admin_email' => 'admin@example.com',
            'locale'      => 'en',
        ]);
        $translator = $this->defaultTranslator($calls);

        $twigEnv = $this->createStub(\Twig\Environment::class);
        $twigEnv->method('render')->willReturnCallback(static function (string $template, array $context = []) use (&$contexts): string {
            $contexts[] = ['template' => $template, 'context' => $context];
            return '';
        });
        $mailTwig = $this->createStub(Twig::class);
        $mailTwig->method('getEnvironment')->willReturn($twigEnv);
        $mailTwig->method('fetch')->willReturn('');

        $mailer = new AuditRecordingMailer();
        $mail   = new MailService(
            $mailer,
            $mailTwig,
            $settings,
            $translator,
            $this->createStub(ThemeManager::class),
        );

        return $this->makeController([
            'settings'   => $settings,
            'translator' => $translator,
            'mail'       => $mail,
        ]);
    }

    public function testOrderConfirmationCustomerSubjectUsesOrderLocale(): void
    {
        $calls      = [];
        $contexts   = [];
        $controller = $this->makeMailController($calls, $contexts);

        $order = new Order('ORD-LOCALE1', ['email' => 'ada@example.com', 'first_name' => 'Ada']);
        $order->setLocale('tr');

        $method = (new \ReflectionClass(CheckoutController::class))->getMethod('sendOrderConfirmationEmail');
        $method->invoke($controller, $order);

        self::assertContains(
            ['Order Confirmation — #:number', [':number' => 'ORD-LOCALE1'], 'tr'],
            $calls,
        );
    }

    public function testPaymentReceivedCustomerSubjectUsesOrderLocale(): void
    {
        $calls      = [];
        $contexts   = [];
        $controller = $this->makeMailController($calls, $contexts);

        $order = new Order('ORD-LOCALE2', ['email' => 'ada@example.com', 'first_name' => 'Ada']);
        $order->setLocale('tr');

        $method = (new \ReflectionClass(CheckoutController::class))->getMethod('sendPaymentReceivedEmail');
        $method->invoke($controller, $order);

        self::assertContains(
            ['Payment Received — #:number', [':number' => 'ORD-LOCALE2'], 'tr'],
            $calls,
        );
    }

    public function testRefundAutoApprovedCustomerSubjectUsesOrderLocale(): void
    {
        $calls      = [];
        $contexts   = [];
        $controller = $this->makeMailController($calls, $contexts);

        $order = new Order('ORD-LOCALE3', ['email' => 'ada@example.com', 'first_name' => 'Ada']);
        $order->setLocale('tr');

        $method = (new \ReflectionClass(CheckoutController::class))->getMethod('sendRefundAutoApprovedEmails');
        $method->invoke($controller, $order, 'reason');

        self::assertContains(
            ['Refund Request Approved — #:number', [':number' => 'ORD-LOCALE3'], 'tr'],
            $calls,
        );
    }

    public function testRefundRequestedCustomerSubjectUsesOrderLocale(): void
    {
        $calls      = [];
        $contexts   = [];
        $controller = $this->makeMailController($calls, $contexts);

        $order = new Order('ORD-LOCALE4', ['email' => 'ada@example.com', 'first_name' => 'Ada']);
        $order->setLocale('tr');

        $method = (new \ReflectionClass(CheckoutController::class))->getMethod('sendRefundRequestedEmails');
        $method->invoke($controller, $order, 'reason');

        self::assertContains(
            ['Refund Request Received — #:number', [':number' => 'ORD-LOCALE4'], 'tr'],
            $calls,
        );
    }

    public function testSavingSameAsBillingAddressDoesNotWipeSavedShippingAddress(): void
    {
        $product  = $this->productStub(true, 0.0);
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('findById')->willReturn($product);

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('generateOrderNumber')->willReturn('ORD-FREE1');

        $db     = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('update')
            ->with(
                VL_DB_PREFIX . 'users',
                $this->callback(static function (array $data): bool {
                    return array_key_exists('billing_address', $data)
                        && !array_key_exists('shipping_address', $data);
                }),
                ['id' => 7],
            )
            ->willReturn(1);

        $controller = $this->makeController([
            'products' => $products,
            'orders'   => $orders,
            'session'  => $this->session([
                'cart'       => ['1' => ['qty' => 1]],
                'user_id'    => 7,
                'user_email' => 'ada@example.com',
            ]),
            'db'       => $db,
        ]);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/checkout')
            ->withParsedBody($this->billingBody(['save_addresses' => '1', 'same_as_billing' => '1']));

        $response = $controller->process($request, new Response());

        self::assertSame(302, $response->getStatusCode());
    }
}

final class AuditRecordingMailer implements MailInterface
{
    /** @var list<MailMessage> */
    public array $messages = [];

    public function send(MailMessage $message): void
    {
        $this->messages[] = $message;
    }

    public function sendBatch(array $messages): void
    {
        foreach ($messages as $message) {
            $this->send($message);
        }
    }

    public function getMaxBatchSize(): int
    {
        return 50;
    }

    public function driverName(): string
    {
        return 'log';
    }
}
