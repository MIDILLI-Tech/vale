<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Admin;

use Psr\Http\Message\ServerRequestInterface as Request;
use ValeApp\Infrastructure\Security\HtmlSanitizer;

/**
 * Body HTML is printed as is on the site and in the admin editor. Only users
 * who may change the settings can store scripts; everybody else's HTML is cleaned.
 */
trait UnfilteredHtmlTrait
{
    private function mayStoreUnfilteredHtml(Request $request): bool
    {
        return HtmlSanitizer::isTrusted(
            (string) $request->getAttribute('user_role', $this->session->get('user_role', 'subscriber')),
            (array) $request->getAttribute('user_permissions', $this->session->get('user_permissions', [])),
        );
    }

    /** Markup an administrator stored before stays when the text was not touched. */
    private function filteredHtml(Request $request, mixed $html, ?string $stored = null): mixed
    {
        if (!is_string($html) || $this->mayStoreUnfilteredHtml($request)) {
            return $html;
        }

        $normalize = static fn (string $value): string => trim(str_replace("\r\n", "\n", $value));
        if ($stored !== null && $normalize($html) === $normalize($stored)) {
            return $html;
        }

        return (new HtmlSanitizer())->sanitize($html);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function filteredContent(Request $request, array $body, ?string $storedBody = null, array $storedMeta = []): array
    {
        if ($this->mayStoreUnfilteredHtml($request)) {
            return $body;
        }

        if (isset($body['body'])) {
            $body['body'] = $this->filteredHtml($request, $body['body'], $storedBody);
        }
        if (is_array($body['meta'] ?? null)) {
            foreach ($body['meta'] as $key => $value) {
                if (!array_key_exists($key, $storedMeta) || $storedMeta[$key] !== $value) {
                    $body['meta'][$key] = $this->filteredMeta($value);
                }
            }
        }

        return $body;
    }

    private function filteredMeta(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->filteredMeta(...), $value);
        }

        return is_string($value) ? (new HtmlSanitizer())->sanitizeValue($value) : $value;
    }
}
