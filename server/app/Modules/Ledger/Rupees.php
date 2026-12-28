<?php

namespace App\Modules\Ledger;

/**
 * Amounts as people type and read them, in rupees, exactly to and from the integer paisa they are
 * stored in (Q-264).
 */
final class Rupees
{
    /** "1290.5", "1,290.50" or "1,00,000"; at most two decimals. */
    public const PATTERN = '/\A(?:[0-9]{1,9}|[0-9]{1,3}(?:,[0-9]{2,3})*,[0-9]{3})(?:\.[0-9]{1,2})?\z/';

    /** The amount typed as paisa, or null when it is not an amount in rupees. */
    public static function toPaisa(string $rupees): ?int
    {
        $rupees = trim($rupees);
        if (preg_match(self::PATTERN, $rupees) !== 1) {
            return null;
        }
        [$whole, $part] = explode('.', str_replace(',', '', $rupees)) + [1 => ''];

        return strlen($whole) > 9 ? null : (int) $whole * 100 + (int) str_pad($part, 2, '0');
    }

    /** Paisa as rupees for a field: "1290.50". */
    public static function plain(int $paisa): string
    {
        return ($paisa < 0 ? '-' : '').intdiv(abs($paisa), 100).'.'.str_pad((string) (abs($paisa) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "Rs 1,290.50". */
    public static function show(int $paisa): string
    {
        $abs = abs($paisa);

        return ($paisa < 0 ? '-' : '').'Rs '.number_format(intdiv($abs, 100)).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
