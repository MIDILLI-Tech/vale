<?php

declare(strict_types=1);

namespace ValeApp\App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Response;
use ValeApp\Domain\Content\RoutingPrefixTypes;
use ValeApp\Infrastructure\Content\RedirectService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Translation\Translator;

class RedirectMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly RedirectService $redirects,
        private readonly Translator $translator,
        private readonly DbalSettingsRepository $settings
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $uri   = $request->getUri();
        $query = $uri->getQuery();

        [$path, $originalPath, $detectedLocale] = $this->normalizePath($uri->getPath());

        // Query-string redirects (e.g. /shop?category=old) must be checked
        // before routing: the base path still renders a 200 page, so waiting
        // for a 404 would leave the redirect dead.
        if ($query !== '') {
            $newPath = $this->redirects->findQueryRedirect($path, $query);
            if ($newPath === null && $originalPath !== $path) {
                $newPath = $this->redirects->findQueryRedirect($originalPath, $query);
            }
            if ($newPath !== null) {
                return $this->redirectResponse($newPath, $detectedLocale, $query);
            }
        }

        $notFound = null;
        try {
            $response = $handler->handle($request);
        } catch (HttpNotFoundException $e) {
            $notFound = $e;
            $response = new Response(404);
        }

        // If the response is a 404, check if we have a redirect for this path
        if ($response->getStatusCode() === 404) {
            $newPath = $this->redirects->findQueryRedirect($path, $query);
            if ($newPath === null) {
                $newPath = $this->redirects->findRedirect($path);
            }

            // If not found with stripped path, try with original path
            if ($newPath === null && $originalPath !== $path) {
                $newPath = $this->redirects->findQueryRedirect($originalPath, $query)
                    ?? $this->redirects->findRedirect($originalPath);
            }

            // Cross-language prefix recovery
            // Example: Active locale is 'en' but user accessed '/hesap/profile' (TR prefix)
            // It should redirect to '/account/profile'
            if ($newPath === null) {
                $prefixTypes = RoutingPrefixTypes::ALL_TYPES;
                $supported   = $this->translator->getSupportedLocales();

                foreach ($prefixTypes as $type) {
                    $globalPrefixKey = 'routing_' . $type . '_prefix';
                    $globalPrefix    = $this->settings->get($globalPrefixKey, RoutingPrefixTypes::DEFAULT_PREFIXES[$type]);
                    $globalPrefix    = '/' . ltrim((string) $globalPrefix, '/');

                    foreach ($supported as $lang) {
                        $localPrefixKey = $globalPrefixKey . '_' . $lang;
                        $localPrefix    = $this->settings->get($localPrefixKey);

                        if ($localPrefix !== null && $localPrefix !== '' && $localPrefix !== '/') {
                            $localPrefix = '/' . ltrim($localPrefix, '/');

                            if ($path === $localPrefix || str_starts_with($path, $localPrefix . '/')) {
                                $suffix  = substr($path, strlen($localPrefix));
                                // Convert to global prefix, then check for an actual redirect
                                $globalPath     = $globalPrefix . $suffix;
                                $foundRedirect  = $this->redirects->findRedirect($globalPath);
                                if ($foundRedirect !== null) {
                                    $newPath = $foundRedirect;
                                    break 2;
                                }
                            }
                        }
                    }
                }
            }

            if ($newPath !== null) {
                return $this->redirectResponse($newPath, $detectedLocale, $query);
            }
        }

        // No redirect applies: let the error handler render the 404 page
        // instead of answering with an empty body.
        if ($notFound !== null) {
            throw $notFound;
        }

        return $response;
    }

    /**
     * Strip the install base path and an optional locale prefix from a path.
     *
     * @return array{0: string, 1: string, 2: ?string} [path, original path, detected locale]
     */
    private function normalizePath(string $path): array
    {
        // The match must end on a segment boundary: with a '/vale' install,
        // '/vale-old-page' is a page of its own, not '/old-page' behind the
        // base path.
        $basePath = __app_base_path();
        if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
            $path = substr($path, strlen($basePath));
        }

        if ($path === '') {
            $path = '/';
        }

        $originalPath   = $path;
        $detectedLocale = null;

        // If multi-language content is enabled, check if the path starts with a locale
        if ($this->settings->get('multi_language_content', '0') === '1') {
            $supported = $this->translator->getSupportedLocales();
            $segments  = explode('/', ltrim($path, '/'));
            $first     = $segments[0] ?? '';
            if ($first !== '' && in_array($first, $supported, true)) {
                $detectedLocale = $first;
                $path           = '/' . implode('/', array_slice($segments, 1));
                if ($path === '') {
                    $path = '/';
                }
            }
        }

        return [$path, $originalPath, $detectedLocale];
    }

    private function redirectResponse(string $newPath, ?string $detectedLocale, string $requestQuery): Response
    {
        $redirectResponse = new Response(301);

        if (str_starts_with($newPath, 'http')) {
            return $redirectResponse->withHeader('Location', $newPath);
        }

        // Split a query embedded in the redirect target (e.g. /shop?category=new)
        // so locale and prefix handling apply to the path only.
        $targetPath  = $newPath;
        $targetQuery = '';
        $questionPos = strpos($newPath, '?');
        if ($questionPos !== false) {
            $targetPath  = substr($newPath, 0, $questionPos);
            $targetQuery = substr($newPath, $questionPos + 1);
        }

        // Maintain the detected locale context if the redirect was found via stripped path
        $targetUrl = $detectedLocale
            ? site_url($targetPath, [], ['lang' => $detectedLocale])
            : site_url($targetPath);

        if ($targetQuery !== '') {
            $targetUrl .= '?' . $targetQuery;
        } elseif ($requestQuery !== '' && !str_contains($targetUrl, '?')) {
            // Query strings (utm_*, page, filters) must survive the hop,
            // otherwise campaign and analytics data is silently dropped.
            $targetUrl .= '?' . $requestQuery;
        }

        return $redirectResponse->withHeader('Location', $targetUrl);
    }
}
