<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Security;

use Masterminds\HTML5;

/**
 * Removes everything that can run code from editor HTML written by users who
 * may not publish unfiltered markup. Block markup, shortcodes, `data-*`
 * attributes and block comments survive, so a cleaned body still opens in the
 * editor unchanged.
 */
final class HtmlSanitizer
{
    private const array ALLOWED = [
        'a', 'abbr', 'address', 'article', 'aside', 'audio', 'b', 'bdi', 'bdo', 'blockquote', 'br', 'button',
        'caption', 'center', 'cite', 'code', 'col', 'colgroup', 'dd', 'del', 'details', 'dfn', 'div', 'dl', 'dt',
        'em', 'figcaption', 'figure', 'font', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'i',
        'iframe', 'img', 'ins', 'kbd', 'li', 'main', 'mark', 'nav', 'ol', 'p', 'picture', 'pre', 'q', 'rp', 'rt',
        'ruby', 's', 'samp', 'section', 'small', 'source', 'span', 'strike', 'strong', 'sub', 'summary', 'sup',
        'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'track', 'tt', 'u', 'ul', 'var', 'video',
        'wbr',
    ];

    /** Removed together with their content; other unknown elements are only unwrapped. */
    private const array DROPPED = [
        'applet', 'base', 'embed', 'frame', 'frameset', 'head', 'input', 'link', 'math', 'meta', 'noembed',
        'noframes', 'noscript', 'object', 'option', 'param', 'plaintext', 'script', 'select', 'style', 'svg',
        'template', 'textarea', 'title', 'xmp',
    ];

    private const array VOID = ['br', 'col', 'hr', 'img', 'source', 'track', 'wbr'];

    private const array DENIED_ATTRIBUTES = [
        'srcdoc', 'formaction', 'form', 'ping', 'nonce', 'is', 'slot', 'autofocus', 'action', 'http-equiv',
    ];

    private const array URL_ATTRIBUTES = ['href', 'src', 'poster', 'cite', 'background', 'longdesc', 'data', 'srcset'];

    /**
     * Character references with a meaning for shortcodes. The parser would
     * decode them, so they travel through it as private-use characters.
     */
    private const array KEPT_REFERENCES = [
        '&quot;' => "\u{E000}",
        '&#039;' => "\u{E001}",
        '&#39;'  => "\u{E002}",
        '&apos;' => "\u{E003}",
        '&#91;'  => "\u{E004}",
        '&#93;'  => "\u{E005}",
    ];

    private const int MAX_DEPTH = 200;

    /** Users who may edit the settings can add scripts to the site anyway. */
    public static function isTrusted(string $role, array $permissions): bool
    {
        return $role === 'super_admin' || in_array('settings.edit', $permissions, true);
    }

    public function sanitize(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $html = mb_scrub($html, 'UTF-8');
        $html = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{E000}-\x{E005}]/u', '', $html) ?? '';
        $html = strtr($html, self::KEPT_REFERENCES);

        $fragment = (new HTML5(['disable_html_ns' => true]))->loadHTMLFragment($html);

        return strtr($this->serializeChildren($fragment, 0), array_flip(self::KEPT_REFERENCES));
    }

    /** A field that is not an HTML editor, but may be printed as HTML or as a link target. */
    public function sanitizeValue(string $value): string
    {
        if (preg_match('/<[a-z\/!?]/i', $value) === 1) {
            return $this->sanitize($value);
        }

        return $this->hasScriptScheme($value) ? '' : $value;
    }

    private function serializeChildren(\DOMNode $parent, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            return '';
        }

        $html = '';
        foreach ($parent->childNodes as $node) {
            $html .= match (true) {
                $node instanceof \DOMText    => $this->escapeText($node->data),
                $node instanceof \DOMComment => $this->serializeComment($node->data),
                $node instanceof \DOMElement => $this->serializeElement($node, $depth),
                default                      => '',
            };
        }

        return $html;
    }

    private function serializeElement(\DOMElement $element, int $depth): string
    {
        $tag = strtolower($element->nodeName);
        if (in_array($tag, self::DROPPED, true)) {
            return '';
        }
        if (!in_array($tag, self::ALLOWED, true)) {
            return $this->serializeChildren($element, $depth + 1);
        }
        if ($tag === 'iframe' && !$this->isEmbeddable($element->getAttribute('src'))) {
            return '';
        }

        $open = '<' . $tag . $this->serializeAttributes($element, $tag) . '>';
        if (in_array($tag, self::VOID, true)) {
            return $open;
        }

        return $open . ($tag === 'iframe' ? '' : $this->serializeChildren($element, $depth + 1)) . '</' . $tag . '>';
    }

    private function serializeAttributes(\DOMElement $element, string $tag): string
    {
        $html = '';
        foreach ($element->attributes as $attribute) {
            $name  = strtolower($attribute->nodeName);
            $value = (string) $attribute->nodeValue;

            // The pattern also rejects Alpine shorthands such as "@click" and ":class".
            if (preg_match('/^[a-z][a-z0-9_-]*$/', $name) !== 1
                || preg_match('/^(?:on|x-|v-|hx-)/', $name) === 1
                || in_array($name, self::DENIED_ATTRIBUTES, true)
                || ($name === 'name' && $tag !== 'a')
            ) {
                continue;
            }

            if ($name === 'data-video-html') {
                $value = rawurlencode($this->sanitize(rawurldecode($value)));
            } elseif ($this->hasScriptScheme($value)) {
                continue;
            } elseif ((in_array($name, self::URL_ATTRIBUTES, true) || str_ends_with($name, '-src'))
                && $this->hasScheme($value, 'data')
                && ($tag !== 'img' || !$this->hasScheme($value, 'data:image/'))
            ) {
                continue;
            } elseif ($name                                                                       === 'style'
                && preg_match('/expression\s*\(|javascript:|-moz-binding|behavior\s*:/i', $value) === 1
            ) {
                continue;
            }

            $html .= ' ' . $name . '="' . $this->escapeAttribute($value) . '"';
        }

        return $html;
    }

    private function serializeComment(string $comment): string
    {
        // Only the comments the editor and imported blocks use as markers.
        return preg_match('/^\s*(?:spacer|more|nextpage|\/?wp:)[^<>]*$/i', $comment) === 1
            && !str_contains($comment, '--')
            ? '<!--' . $comment . '-->'
            : '';
    }

    private function isEmbeddable(string $src): bool
    {
        return preg_match('#^(?:https?:)?//[^\s"<>]+$|^/[^\s"<>]*$#i', $this->plain($src)) === 1;
    }

    private function hasScriptScheme(string $value): bool
    {
        return $this->hasScheme($value, 'javascript') || $this->hasScheme($value, 'vbscript');
    }

    /** Browsers ignore control characters and whitespace in front of and inside a scheme. */
    private function hasScheme(string $value, string $scheme): bool
    {
        $compact = preg_replace('/[\x00-\x20\x7F-\xA0\x{200B}-\x{200F}\x{2028}\x{2029}\x{FEFF}]+/u', '', $this->plain($value)) ?? '';
        $compact = strtolower($compact);

        return str_starts_with($compact, str_contains($scheme, ':') ? $scheme : $scheme . ':');
    }

    private function plain(string $value): string
    {
        $references = array_flip(self::KEPT_REFERENCES);
        $value      = strtr($value, $references);

        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function escapeText(string $text): string
    {
        return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', "\u{A0}" => '&nbsp;']);
    }

    /** Brackets are escaped too: a shortcode must not expand inside an attribute. */
    private function escapeAttribute(string $value): string
    {
        return strtr($value, [
            '&'        => '&amp;',
            '"'        => '&quot;',
            '<'        => '&lt;',
            '>'        => '&gt;',
            '['        => '&#91;',
            "\u{A0}"   => '&nbsp;',
        ]);
    }
}
