<?php

declare(strict_types=1);

namespace ValeApp\App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;
use ValeApp\Application\Consent\ConsentService;
use ValeApp\Domain\Content\RoutingPrefixTypes;
use ValeApp\Infrastructure\Cache\PageCache;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Translation\Translator;

/**
 * Page cache middleware — serves cached HTML before the app stack runs.
 *
 * Only caches GET requests for guest visitors (any authenticated session
 * bypasses the cache entirely). Stores the full rendered response as a
 * flat HTML file.
 */
final class PageCacheMiddleware implements MiddlewareInterface
{
    /** Stands in for the per-session CSRF token inside stored pages. */
    private const CSRF_PLACEHOLDER = '%%VL_PAGE_CACHE_CSRF%%';

    /** Session key CsrfManager keeps its token under. */
    private const CSRF_SESSION_KEY = '_csrf_tokens';

    /** @var list<string>|null */
    private ?array $exclusionPatterns = null;

    public function __construct(
        private readonly PageCache $cache,
        private readonly DbalSettingsRepository $settings,
        private readonly ConsentService $consent,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Only cache GET requests
        if ($request->getMethod() !== 'GET' || !$this->cache->isEnabled()) {
            return $handler->handle($request);
        }

        // If a session cookie exists, ensure the session is started so we can
        // inspect flash data that was set on the previous (POST) request.
        $this->ensureSessionIfCookieExists();

        $url = (string) $request->getUri();

        // Never serve or store cached pages for authenticated visitors:
        // personalized output (user identity, cart badge) must not leak
        // into responses shared with other visitors of the same role.
        if ($this->hasAuthenticatedUser() || $this->hasPersonalizedSession()) {
            return $this->markSkip($handler->handle($request));
        }

        // Skip cache for dynamic, prefix-configurable areas
        if ($this->isExcludedPath($this->pathWithoutBase($request->getUri()->getPath()))) {
            return $this->markSkip($handler->handle($request));
        }

        // Free-text searches are practically unique: storing each term would only
        // let visitors fill the disk with pages nobody requests again.
        if (isset($request->getQueryParams()['search'])) {
            return $this->markSkip($handler->handle($request));
        }

        // Skip cache entirely when flash messages are pending (e.g. after add-to-cart)
        if ($this->hasFlashMessages()) {
            $response = $handler->handle($request);
            // Don't cache a response that contains a one-time flash message
            return $response->withHeader('X-Vale-Cache', 'SKIP');
        }

        $locale = $request->getAttribute('locale', '');

        // Include the resolved locale in the cache key so that pages cached
        // under one locale (e.g. / -> en) are not served for another (e.g. /tr/).
        // It travels next to the URL, never inside its query string, so a visitor
        // cannot forge another locale's entry with ?_locale=...
        $variant = 'guest|locale=' . (is_string($locale) ? $locale : '');

        // Consent-gated markup differs per visitor, so the key carries the
        // consent variant (policy version + decision + accepted categories).
        // The variant is bounded — it never includes the visitor's consent id —
        // and the banner fetches its CSRF token separately, so one cached page
        // is safe to share with every visitor in the same state.
        if ($this->consent->enabled()) {
            $rawConsent = $_COOKIE[$this->consent->cookieName()] ?? null;
            // A GPC visitor receives a different page (no marketing), so the
            // signal belongs in the cache key too.
            $gpc     = $this->globalPrivacyControl();
            $consent = $this->consent->cacheVariant(is_string($rawConsent) ? $rawConsent : null, $gpc);
            $variant .= '|consent=' . $consent;
        }

        // Try to serve from cache
        $cached = $this->cache->get($url, $variant);
        if ($cached !== null) {
            $cached = $this->injectCsrfToken($cached);
        }
        if ($cached !== null) {
            $response = new Response(200);
            $response->getBody()->write($cached);
            return $response
                ->withHeader('Content-Type', 'text/html; charset=UTF-8')
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader('X-Vale-Cache', 'HIT');
        }

        // Generate response
        $response = $handler->handle($request);

        // Cache successful HTML responses (skip if page has dynamic shortcodes)
        if ($response->getStatusCode() === 200 && $this->isHtmlResponse($response)) {
            $body = (string) $response->getBody();
            if ($this->isShareable($body)) {
                $this->cache->put($url, $this->maskCsrfToken($body), $variant);
            }
        }

        return $response->withHeader('X-Vale-Cache', 'MISS');
    }

    private function hasAuthenticatedUser(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id']);
    }

    /**
     * Guests carry state that is rendered into the page as well: the cart
     * badge, the selected currency (every price) and a theme preview.
     */
    private function hasPersonalizedSession(): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        return !empty($_SESSION['cart'])
            || !empty($_SESSION['selected_currency'])
            || !empty($_SESSION['preview_theme']);
    }

    /**
     * Embedded forms and the math captcha keep their expected answer in the
     * session of the visitor they were rendered for.
     */
    private function isShareable(string $body): bool
    {
        return $body !== ''
            && !str_contains($body, 'vl-embedded-form')
            && !str_contains($body, 'vl-newsletter-form')
            && !str_contains($body, 'name="captcha_answer"');
    }

    /** Never store the first visitor's CSRF token in a page everybody receives. */
    private function maskCsrfToken(string $body): string
    {
        $token = $_SESSION[self::CSRF_SESSION_KEY] ?? null;

        return is_string($token) && $token !== ''
            ? str_replace($token, self::CSRF_PLACEHOLDER, $body)
            : $body;
    }

    /**
     * Give the visitor a token of their own session, or null when the page
     * needs one and no session is available (the page is then rendered).
     */
    private function injectCsrfToken(string $html): ?string
    {
        if (!str_contains($html, self::CSRF_PLACEHOLDER)) {
            return $html;
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }

        $token = $_SESSION[self::CSRF_SESSION_KEY] ?? null;
        if (!is_string($token) || $token === '') {
            $token                            = bin2hex(random_bytes(32));
            $_SESSION[self::CSRF_SESSION_KEY] = $token;
        }

        return str_replace(self::CSRF_PLACEHOLDER, $token, $html);
    }

    /** Patterns are root-relative; on a '/vale' install the URI is not. */
    private function pathWithoutBase(string $path): string
    {
        $base = __app_base_path();
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }

        return $path === '' ? '/' : $path;
    }

    private function markSkip(ResponseInterface $response): ResponseInterface
    {
        return $response->withHeader('X-Vale-Cache', 'SKIP');
    }

    /**
     * Exclusion patterns merge the static defaults with the configured
     * routing prefixes so that renamed prefixes (e.g. /account -> /hesap)
     * stay excluded. Localized prefixes are included per supported locale.
     *
     * @return list<string>
     */
    private function exclusionPatterns(): array
    {
        if ($this->exclusionPatterns !== null) {
            return $this->exclusionPatterns;
        }

        $patterns = [
            '/admin*',
            '/api/*',
            '/pay/*',
            '/webhooks/*',
            '/cron/*',
            '/preview/*',
            // Trailing * is essential: sub-pages such as /login/two-factor
            // embed per-session CSRF tokens and must never be cached.
            '/cart*',
            '/checkout*',
            '/account*',
            '/login*',
            '/register*',
            '/logout',
            // Consent endpoints answer with a per-session token / set a cookie
            // and must never be stored as a shared page.
            '/consent',
            '/consent/*',
            // Token links change state on GET: a stored "unsubscribed" page
            // would answer the next click without unsubscribing anybody.
            '/newsletter/*',
            '/downloads/*',
            '/auth/*',
        ];

        try {
            $prefixTypes = ['cart', 'checkout', 'membership', 'account', 'login', 'register', 'logout',
                            'forgot_password', 'reset_password', 'verify_email'];
            $multiLang   = ($this->settings->get('multi_language_content', '0') ?? '0') === '1';
            $locales     = [];

            if ($multiLang) {
                $translator = Translator::getInstance();
                $locales    = $translator?->getSupportedLocales() ?? [];
            }

            foreach ($prefixTypes as $type) {
                $default   = RoutingPrefixTypes::DEFAULT_PREFIXES[$type];
                $globalKey = 'routing_' . $type . '_prefix';
                $keys      = [$globalKey];

                foreach ($locales as $locale) {
                    $keys[] = $globalKey . '_' . $locale;
                }

                foreach ($keys as $key) {
                    $value = $this->settings->get($key, $default);
                    if (!is_string($value) || trim($value) === '' || trim($value) === '/') {
                        continue;
                    }
                    $pattern    = '/' . ltrim(trim($value), '/');
                    $patterns[] = rtrim($pattern, '/') . '*';
                }
            }
        } catch (\Throwable) {
            // Settings unavailable (e.g. pre-install state) — keep defaults
        }

        $this->exclusionPatterns = array_values(array_unique($patterns));

        return $this->exclusionPatterns;
    }

    private function isExcludedPath(string $path): bool
    {
        foreach ($this->exclusionPatterns() as $pattern) {
            if (fnmatch($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this request carries a Global Privacy Control opt-out that the
     * operator has switched on. Such a visitor gets a page without marketing,
     * so the signal must be part of the cache key.
     */
    private function globalPrivacyControl(): bool
    {
        if (($this->settings->get('consent_us_optout_enabled', '0') ?? '0') !== '1') {
            return false;
        }

        return trim((string) ($_SERVER['HTTP_SEC_GPC'] ?? '')) === '1';
    }

    private function isHtmlResponse(ResponseInterface $response): bool
    {
        $contentType = $response->getHeaderLine('Content-Type');
        return str_contains($contentType, 'text/html') || $contentType === '';
    }

    /**
     * Start the native PHP session if a session cookie was sent but the
     * session has not been opened yet. This lets us peek at flash data
     * without waiting for SessionManager (which runs later in the stack).
     */
    private function ensureSessionIfCookieExists(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (!empty($_COOKIE[session_name()] ?? $_COOKIE['vl_session'] ?? null)) {
            session_name('vl_session');
            session_start();
        }
    }

    private function hasFlashMessages(): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        foreach (['success', 'error', 'info', 'warning'] as $type) {
            if (!empty($_SESSION['flash_' . $type])) {
                return true;
            }
        }
        return false;
    }
}
