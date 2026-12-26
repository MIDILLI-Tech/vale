<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\EInvoice;

final class XmlText
{
    /**
     * Escapes a value and drops what XML 1.0 cannot carry: control characters
     * make the document ill-formed even when written as entities.
     */
    public static function escape(string $value): string
    {
        $clean = mb_scrub($value, 'UTF-8');
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $clean) ?? '';

        return htmlspecialchars($clean, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** Net unit prices keep enough digits for quantity x price to give the line total. */
    public static function unitPrice(float $value): string
    {
        [$whole, $fraction] = explode('.', number_format($value, 8, '.', ''));

        return $whole . '.' . str_pad(rtrim($fraction, '0'), 2, '0');
    }
}
