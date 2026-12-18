<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * Amounts. Montonio takes them as numbers with at most 2 decimals (99.99) and answers an order's amounts as text
 * ("99.99"); the fake keeps them in cents, so refunds add up without float rounding.
 */
final class Money
{
    /**
     * An amount from a request in cents: a JSON number or a numeric string, not negative, at most 2 decimals. Null when
     * it is none of those (12.345, -1, "1e3", true).
     *
     * @param mixed $amount
     * @return int|null
     */
    public static function cents(mixed $amount): ?int
    {
        if (is_int($amount)) {
            return $amount >= 0 && $amount <= 9_999_999_999 ? $amount * 100 : null;
        }
        if (is_float($amount)) {
            if (!is_finite($amount) || $amount < 0 || $amount > 9_999_999_999) {
                return null;
            }
            $cents = (int)round($amount * 100);

            // Only a number that is some whole cents passes (12.3, 0.05), 12.345 does not. A sum of floats a hair off
            // whole cents (0.1 + 0.2) counts as those cents: a shop that adds up its line items sends such sums.
            return abs($cents / 100 - $amount) < 0.000001 ? $cents : null;
        }
        if (!is_string($amount) || preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/', $amount, $match) !== 1) {
            return null;
        }

        return (int)$match[1] * 100 + (int)str_pad($match[2] ?? '', 2, '0');
    }

    /**
     * Cents as a JSON number (tokens, availableForRefund, refunds).
     *
     * @param int $cents
     * @return float
     */
    public static function amount(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /**
     * Cents as text with 2 decimals, as an order's grandTotal and the pages show them.
     *
     * @param int $cents
     * @return string
     */
    public static function text(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Cents as Montonio writes an amount in an error message: no trailing zeros (10, 10.5, 0.05).
     *
     * @param int $cents
     * @return string
     */
    public static function plain(int $cents): string
    {
        return rtrim(rtrim(self::text($cents), '0'), '.');
    }
}
