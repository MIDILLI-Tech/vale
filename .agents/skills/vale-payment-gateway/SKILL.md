---
name: vale-payment-gateway
description: "Adds a new payment gateway to Vale end-to-end by asking a few questions (provider name/slug, redirect vs client-secret flow, webhook support, refund/subscription needs, sandbox mode) and then generating the full skeleton: gateway class implementing PaymentGatewayInterface, reference-data entries, DI factory + Checkout/Order/WebhookController wiring, admin settings block, storefront checkout radio, webhook route, and translation keys. USE FOR: 'add payment provider', new gateway integration, integrate PSP/checkout provider. DO NOT USE FOR: configuring existing gateways via admin settings, outbound webhooks to external systems (use vale-webhook), subscription plans/membership UI."
license: AGPL-3.0
metadata:
  project: vale/vale
  reference: vale-docs/en/latest/developer/payment-gateways.md
---

# Add a Payment Gateway

Vale's checkout flow is gateway-agnostic. A new gateway only needs: one class implementing `PaymentGatewayInterface` plus convention-based registration points. Reference implementations: `src/Infrastructure/Payment/{Stripe,PayPal,Mollie,TwoCheckoutGateway,CheckoutComGateway}.php`.

## Phase 1 — Ask (required before writing any code)

1. **Provider name + slug** — slug is used everywhere (`payment_method` column, route segments, settings keys). e.g. name "FooPay", slug `foopay`.
2. **Payment flow**: `redirect` (hosted checkout, customer approves on provider site) or `client_secret` (embedded SDK collects card in-place)?
3. **Webhooks?** If yes: signature scheme (HMAC-SHA256 header? which header name?), and event names for paid/failed.
4. **Refund support?** Subscription support? (both optional)
5. **Sandbox/test mode toggle?** API base URLs for test/live?

## Phase 2 — Generate

### Step 1 — Gateway class: `src/Infrastructure/Payment/FooPayGateway.php`

> API base URLs MUST come from the `payment_api` catalog in
> `config/reference-data.php` via `PaymentApiUrls::fromFile()` — never hardcode
> `https://api.foopay.com` in the class. Add the provider's sandbox/live bases
> to the catalog in the same change (see Step 2).

```php
<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Payment;

use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Port\PaymentGatewayInterface;

final class FooPayGateway implements PaymentGatewayInterface
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $webhookSecret = '',
        private readonly string $successUrl = '',
        private readonly string $cancelUrl = '',
        private readonly bool $sandbox = true,
    ) {
    }

    public function getName(): string
    {
        return 'foopay';
    }

    public function createPayment(Order $order): array
    {
        // redirect flow → return ['redirect_url' => ..., 'payment_id' => ...]
        // client-secret flow → return ['client_secret' => ..., 'payment_id' => ...]
        $response = $this->apiRequest('POST', '/v1/charges', [
            'amount'     => Money::toMinorUnits((float) $order->getTotal(), $order->getCurrency()),
            'currency'   => strtoupper($order->getCurrency()),
            'metadata'   => ['order_number' => $order->getOrderNumber()],
            'return_url' => $this->successUrl,
            'cancel_url' => $this->cancelUrl,
        ]);

        return [
            'redirect_url' => (string) ($response['approval_url'] ?? ''),
            'payment_id'   => (string) ($response['id'] ?? ''),
        ];
    }

    public function verifyPayment(string $paymentId): array
    {
        $charge = $this->apiRequest('GET', '/v1/charges/' . rawurlencode($paymentId));

        $status = match ((string) ($charge['status'] ?? '')) {
            'succeeded' => 'paid',
            'failed'    => 'failed',
            'canceled'  => 'cancelled',
            default     => 'pending',
        };

        return [
            'status'         => $status,
            'transaction_id' => (string) ($charge['id'] ?? $paymentId),
        ] + self::paymentFacts($charge);
    }

    /**
     * What was really paid, so PaymentConfirmation can compare it with the order.
     *
     * @param array<string,mixed> $charge
     * @return array{order_number?: string, amount?: int, currency?: string}
     */
    private static function paymentFacts(array $charge): array
    {
        $facts = [];
        if (!empty($charge['metadata']['order_number'])) {
            $facts['order_number'] = (string) $charge['metadata']['order_number'];
        }
        // FooPay reports minor units; for decimal strings use Money::toMinorUnits().
        if (is_int($charge['amount'] ?? null) && !empty($charge['currency'])) {
            $facts['amount']   = $charge['amount'];
            $facts['currency'] = strtoupper((string) $charge['currency']);
        }

        return $facts;
    }

    public function handleWebhook(string $payload, string $signature): ?array
    {
        if ($this->webhookSecret === '' || !$this->isValidSignature($payload, $signature)) {
            return null;
        }
        $event = json_decode($payload, true);
        if (!is_array($event)) {
            return null;
        }

        $charge      = is_array($event['data']['charge'] ?? null) ? $event['data']['charge'] : [];
        $orderNumber = (string) ($charge['metadata']['order_number'] ?? '');
        if ($orderNumber === '') {
            return null;
        }

        return match ((string) ($event['event_type'] ?? '')) {
            'charge.succeeded' => [
                'event'      => 'payment_succeeded',
                'order_id'   => $orderNumber, // the order NUMBER, despite the key name
                'status'     => 'paid',
                'payment_id' => (string) ($charge['id'] ?? ''),
            ] + self::paymentFacts($charge),
            'charge.failed' => [
                'event'      => 'payment_failed',
                'order_id'   => $orderNumber,
                'status'     => 'failed',
                'payment_id' => (string) ($charge['id'] ?? ''),
            ],
            default => null,
        };
    }

    /** @return array<string,mixed> */
    private function apiRequest(string $method, string $path, array $body = []): array
    {
        $http = HttpTransport::request(
            $method,
            PaymentApiUrls::fromFile()->foopayBase($this->sandbox) . $path, // base URL from payment_api catalog
            ['Authorization: Bearer ' . $this->apiKey, 'Content-Type: application/json'],
            $body === [] ? null : (string) json_encode($body),
            15,
        );
        if (!$http['ok']) {
            throw new \RuntimeException('FooPay HTTP error: ' . $http['error']);
        }
        // 'ok' only means "a response arrived" — 4xx/5xx still need the status check.
        $result = json_decode($http['body'], true);
        if ($http['status'] < 200 || $http['status'] >= 300 || !is_array($result)) {
            throw new \RuntimeException('FooPay API error (HTTP ' . $http['status'] . ')');
        }
        return $result;
    }

    private function isValidSignature(string $payload, string $signature): bool
    {
        $expected = hash_hmac('sha256', $payload, $this->webhookSecret);
        return hash_equals($expected, $signature);
    }
}
```

Interface contract:
- `getName()` — unique slug; matches settings keys and route segments.
- `createPayment()` — `redirect_url` XOR `client_secret`; always `payment_id`.
- `verifyPayment()` — maps provider status to exactly one of `paid|failed|cancelled|pending`.
- `handleWebhook()` — return `null` to ignore; **fail-closed** (no secret configured ⇒ reject).
- `verifyPayment()` and paid `handleWebhook()` results must carry what was really paid: `order_number`, `amount` (minor units via `Money::toMinorUnits()`, never `* 100`) and `currency`. `PaymentConfirmation` compares them with the order; `PaymentSettlement` then marks the order as paid exactly once, whether the browser return or the webhook comes first. Never set a paid status on the order yourself.
- An order can be paid and still `on-hold`: when a re-opened order pays with a coupon that is used up by now, `PaymentSettlement` records the payment, writes the `coupon_limit_exceeded` log entry and returns `false`. Never treat `on-hold` alone as unpaid; check `paid_at`.
- Order status changes that must happen only once (settle, refund, cancel) claim the row first: `OrderRepositoryInterface::claimPayment()` / `claimStatus()`. Only the caller that gets `true` talks to the provider.
- Membership coupons with a usage limit are reserved in `CouponHoldStore` while the customer pays. A gateway with subscription checkout must let its session expire before the hold does (Stripe: `expires_at`).
- A temporary provider failure inside `handleWebhook()` must throw (→ HTTP 500, the provider retries); `null` acknowledges the event for good.
- Never put a provider's raw error text into a customer-facing message; log it.

Optional extras when the user asked for them (see StripeGateway): `refundPayment()`, `createSubscription()`, `cancelSubscription()`, `retrieveCheckoutSession()`.

### Step 2 — `config/reference-data.php`

Two entries per gateway:

1. Append under `signup_urls.payment_gateways` (dashboard/signup links):

```php
'foopay' => [
    'name'       => 'FooPay',
    'signup_url' => 'https://foopay.com/signup',
    'api_urls'   => [
        'test' => 'https://sandbox.foopay.com/keys',
        'live' => 'https://dashboard.foopay.com/keys',
    ],
],
```

2. Append under `payment_api` (runtime API base URLs — the single source of
truth read by `PaymentApiUrls::fromFile()`):

```php
'foopay' => [
    'api_base_sandbox' => 'https://sandbox-api.foopay.com',
    'api_base_live'    => 'https://api.foopay.com',
    // Hosted checkout origin(s); add 'script_src' as well when an SDK is loaded.
    'checkout_src'     => 'https://checkout.foopay.com',
],
```

Then add a matching accessor on `src/Infrastructure/Payment/PaymentApiUrls.php`
(`foopayBase(bool $sandbox)`, modelled on `paypalBase()`). It must go through
`require()`, which throws when the catalog entry is missing — no hardcoded fallback.

`SecurityHeadersMiddleware` merges `checkout_src` into the CSP `form-action` and
`script_src` into `script-src`. Without `checkout_src` the browser blocks the
redirect from `POST /checkout` to the provider.

### Step 3 — DI factory in `config/services.php`

```php
\ValeApp\Infrastructure\Payment\FooPayGateway::class => factory(function ($c) {
    $settings = $c->get(DbalSettingsRepository::class);
    $appUrl   = rtrim((string) env('APP_URL', $c->get('config.app')['url']), '/');

    return new \ValeApp\Infrastructure\Payment\FooPayGateway(
        $settings->get('foopay_api_key', '') ?? '',
        $settings->get('foopay_webhook_secret', '') ?? '',
        $appUrl . '/checkout/success',
        $appUrl . '/checkout/cancel',
        $settings->get('foopay_sandbox', '1') === '1',
    );
}),
```

Settings are read from DB at runtime — admin can change keys without code edits. Add every secret key (`foopay_api_key`, `foopay_webhook_secret`) to the encrypted-key lists in `DbalSettingsRepository`, `KeyGenerateCommand` and `DoctorCommand`; otherwise it is stored in plain text.

### Step 4 — Controller wiring in `config/services.php`

- `CheckoutController::class` → add `get(FooPayGateway::class)` to its `gateways` constructorParameter array.
- `Front\WebhookController::class` → same `gateways` array.
- `Admin\OrderController::class` → `->constructorParameter('foopayGateway', get(FooPayGateway::class))` + declare `private readonly ?FooPayGateway $foopayGateway = null,` in the constructor + `use` import at top. Also add it to the gateway array and, with refund support, to the refund `match` in that controller (grep `mollieGateway`).
- **Optional controller dependencies must be registered explicitly.** PHP-DI falls back to the `null` default for a nullable constructor param even when the class is bound, so `Admin\PaymentController` needs `autowire()->constructorParameter('stripeGateway', get(StripeGateway::class))->constructorParameter('cache', get(CacheInterface::class))`. `ContainerSmokeTest::test_optional_class_dependencies_are_injected` fails otherwise.
- If the provider needs an admin-side helper endpoint (Stripe does: the live payment-method list for the Custom chips), put the read-only `GET` route in the `settings.view` group next to `/maintenance/stats`, keep the Stripe API knowledge in the gateway class (`StripeGateway::fetchAvailablePaymentMethods()`) and cache the response in the PSR-16 cache — never store derived API data in the settings table.

### Step 5 — Admin settings block: `resources/views/admin/settings/_ecommerce_payment.twig`

This is the ONLY admin UI (standalone `resources/views/admin/payment/wizard.twig` was removed; `GET /admin/payment` redirects to Settings → E-Commerce → Payment). Copy the Mollie card as template:

- Card wrapper MUST have `data-provider-card="<slug>"`.
- ONE form per card (`id="pay-save-<slug>"`, posts to `/admin/payment/save`) with a single `Save & Test Gateway` submit button using `formaction` pointing at `/admin/payment/test`, so it always submits the typed values — never build a second test-only form and never copy values with `document.querySelector()` JS (that pattern sent the wrong card's inputs and silently tested stale values). Bank Transfer (no API test) keeps a plain `Save` button instead.
- Header badges: `Enabled`/`Disabled` + `Tested`/`Not tested` (from `paymentConfig.<slug>.tested`, i.e. `{slug}_tested_ok`) + `★ Default` when `default_gw == '<slug>'`. Below the header a one-line status hint (`Accepting payments.` / `Test passed — switch on…` / `Save credentials, then run Save & Test.`).
- Enable switch: for API providers the switch is rendered DISABLED with hint `Test the connection first to enable.` until `{slug}_tested_ok == '1'` (a successful `POST /admin/payment/test` now auto-enables the provider). Bank Transfer instead gates on required fields (`Test the connection…`→`Complete the required fields to enable.`, badge `No test needed`).
- The `Save & Test Gateway` button is ALWAYS rendered — never wrap it in `{% if secret %}` (that was the "empty card" bug).
- Default row: when active show a non-clickable `✓ Default Gateway — Preselected at checkout.` badge; when enabled-but-not-default show `Set Default` (`POST /admin/payment/default`); when disabled show the same label as a disabled button with `Enable this provider first.` tooltip.
- Minimum fields: API key input (`name="api_key"`, posted to `/admin/payment/save`), webhook secret input, optional sandbox toggle, sign-up link from `signup_urls`. Use Tailwind classes **with `dark:` variants** on every color (AGENTS.md §16).
- Backend: add the provider to `PaymentController::buildConfig()` (`enabled` + `tested` keys) to `PROVIDER_SETTING_KEYS`, `persistProvider()`, `runConnectionTest()` and to every `in_array(...)` / `$allowedProviders` allow-list (grep `'mollie'`). Add it to `$gateways` and the sandbox checks in `DashboardController` too. `SettingsController` reuses `buildConfig()` — no duplication.

### Step 6 — Wizard step: REMOVED

Do not create `resources/views/admin/payment/wizard.twig`. There is no wizard anymore by design.

### Step 7 — Storefront radio: `resources/views/shop/checkout.twig`

Add a `{% if foopay_enabled %}` radio block following the Mollie block, and extend the "no gateway enabled" fallback condition with `and not foopay_enabled` and the `_hasGateway` condition with `or foopay_enabled`.

`CheckoutController` lists the providers by name (grep `mollie`). Extend all of them, otherwise the radio never shows or the payment is never confirmed:

- `index()` and the re-render after a validation error: `foopay_enabled` / `foopay_label` / `foopay_via` template variables, `$activeCount`, `$activeGateway`, `$gateways`
- `resolveCheckoutGateway()` allow-list
- the success-return branch `in_array($method, ['mollie', 'twocheckout'], true)`, which verifies the payment id kept in the session
- the payment-method label map

### Step 8 — Webhook route (only if webhooks): `routes/web.php`

```php
$app->post('/webhooks/foopay', [WebhookController::class, 'foopay'])->setName('webhooks.foopay');
```

`WebhookController::handle()` is private, so every provider gets its own public method naming its signature header:

```php
public function foopay(Request $request, Response $response): Response
{
    return $this->handle($request, $response, 'foopay', 'X-FooPay-Signature');
}
```

`handle()` picks the gateway whose `getName()` matches: not wired → 503, exception → 500 (the provider retries), `null` → 200.

### Step 9 — Translations

Add the gateway's admin-facing strings to `resources/lang/en.json` and the other catalogs (`de`, `es`, `fr`, `it`, `tr`), or run `composer translations` after edits.

Settings key convention (nothing to create — documented behavior):

```
{slug}_enabled | {slug}_label | {slug}_api_key | {slug}_webhook_secret | {slug}_sandbox
```

## Phase 3 — Verify

- `php -l` each touched PHP file
- `composer lint:changed`
- Boot check: instantiate through container (or hit `/admin/settings` page render)
- Manual test path: enable gateway in admin → add product to cart → checkout → confirm `createPayment` call fires
- Remind: docs update in vale-docs (`developer/payment-gateways.md` mentions built-ins) if this becomes core

## Checklist (report completion against it)

- [ ] Gateway class implements all 4 interface methods
- [ ] `reference-data.php`: `signup_urls` + `payment_api` entries incl. `checkout_src` (slug === getName())
- [ ] `services.php`: factory + 3 controller wirings
- [ ] `OrderController.php`: nullable property + use import
- [ ] `_ecommerce_payment.twig` admin card (dark: variants included, `data-provider-card` + `pay-save-<slug>` conventions followed; no wizard file)
- [ ] `PaymentController::buildConfig()` + allow-lists extended with the new slug
- [ ] `CheckoutController` provider lists extended (template vars, allow-list, success return, labels)
- [ ] Secret keys added to the encrypted-key lists
- [ ] `checkout.twig` radio + no-gateway fallback extended
- [ ] webhook route + fail-closed verification
- [ ] lang files updated
- [ ] **All 4 themes** (default, dark, nova, vivid) updated if the gateway adds storefront UI elements — see AGENTS.md §22
