<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Front;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use ValeApp\Infrastructure\ExchangeRate\ExchangeRateService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;

/**
 * POST /set-currency
 *
 * Stores the visitor's preferred currency in the session, validated against the
 * admin-configured allowed/blocked currency lists.
 */
final class CurrencyController
{
    public function __construct(
        private readonly SessionManager $session,
        private readonly DbalSettingsRepository $settings,
        private readonly ExchangeRateService $exchangeRates,
    ) {
    }

    public function set(Request $request, Response $response): Response
    {
        $body     = (array) $request->getParsedBody();
        $code     = is_string($body['currency'] ?? null) ? strtoupper(trim($body['currency'])) : '';
        $referer  = $this->safeReferer($request);

        if ($code !== '' && in_array($code, $this->knownCurrencies(), true)) {
            $allowed = $this->parseList($this->settings->get('allowed_currencies', ''));
            $blocked = $this->parseList($this->settings->get('blocked_currencies', ''));
            $default = strtoupper($this->settings->get('currency', 'USD') ?? 'USD');

            $passesAllowed = $code === $default || in_array($code, $allowed, true);
            $passesBlocked = !in_array($code, $blocked, true);

            // Without a rate, prices would be converted 1:1 (100 EUR -> 100 JPY).
            if ($passesAllowed && $passesBlocked && $this->exchangeRates->hasRate($default, $code)) {
                // Switching back to the store default -> clear session override
                if ($code === $default) {
                    $this->session->remove('selected_currency');
                } else {
                    $this->session->set('selected_currency', $code);
                }
            }
        }

        return $response->withHeader('Location', $referer)->withStatus(302);
    }

    private function safeReferer(Request $request): string
    {
        $referer = trim($request->getHeaderLine('Referer'));
        if ($referer === '' || preg_match('/[\x00-\x1f\x7f]/', $referer) === 1) {
            return '/';
        }

        if (str_starts_with($referer, '/') && !str_starts_with($referer, '//') && !str_contains($referer, '\\')) {
            return $referer;
        }

        $parts = parse_url($referer);
        if (
            $parts === false
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
        ) {
            return '/';
        }

        $host = $request->getUri()->getHost();
        if ($host === '') {
            $appHost = parse_url((string) env('APP_URL', ''), PHP_URL_HOST);
            $host    = is_string($appHost) ? $appHost : '';
        }
        if ($host === '' || strcasecmp($host, (string) $parts['host']) !== 0) {
            return '/';
        }

        $path = (string) ($parts['path'] ?? '/');
        if ($path === '' || $path[0] !== '/') {
            $path = '/';
        }
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        return $path . $query;
    }

    /** @return string[] */
    private function parseList(string $raw): array
    {
        return array_values(array_filter(array_map('strtoupper', array_map('trim', explode(',', $raw)))));
    }

    /** @return string[] */
    private function knownCurrencies(): array
    {
        $referenceData = require dirname(__DIR__, 3) . '/config/reference-data.php';
        $currencies    = is_array($referenceData['currencies'] ?? null) ? $referenceData['currencies'] : [];

        $codes = [];
        foreach ($currencies as $currency) {
            $code = strtoupper(trim((string) ($currency['code'] ?? '')));
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        return array_values(array_unique($codes));
    }
}
