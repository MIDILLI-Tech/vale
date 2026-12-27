<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Content;

/**
 * Deliberately tiny markdown subset for public profile bios: paragraphs,
 * **bold**, *italic*, _italic_ and http(s) links. The input is escaped before
 * any markup is added, so the renderer cannot emit untrusted HTML.
 */
final class MiniMarkdown
{
    public static function render(?string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim((string) $text));
        if ($text === '') {
            return '';
        }

        $html = '';
        foreach (preg_split('/\n{2,}/', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }

            $html .= '<p>' . self::inline($paragraph) . '</p>';
        }

        return $html;
    }

    private static function inline(string $text): string
    {
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Links are replaced with placeholders first so emphasis markers inside
        // the URL cannot corrupt the anchor markup. Emphasis in the label still runs.
        $links = [];
        $text  = preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/i',
            static function (array $m) use (&$links): string {
                $key         = "\x00VLLINK" . count($links) . "\x00";
                $links[$key] = '<a href="' . $m[2] . '" rel="nofollow noopener" target="_blank">'
                    . self::emphasis($m[1]) . '</a>';

                return $key;
            },
            $text,
        ) ?? $text;

        $text = self::emphasis($text);

        if ($links !== []) {
            $text = strtr($text, $links);
        }

        return nl2br($text, false);
    }

    private static function emphasis(string $text): string
    {
        $text = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text)                               ?? $text;
        $text = preg_replace('/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/s', '<em>$1</em>', $text)                 ?? $text;
        $text = preg_replace('/(?<![A-Za-z0-9_])_(?!_)(.+?)(?<!_)_(?![A-Za-z0-9_])/s', '<em>$1</em>', $text) ?? $text;

        return $text;
    }
}
