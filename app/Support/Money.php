<?php

namespace App\Support;

/**
 * Money is stored and computed as integer nanodollars (1 USD = 1e9 nano).
 * Pixelforge reports costs with 9 decimals, so nanodollars hold them exactly.
 * Never use floats for money.
 */
final class Money
{
    public const NANO_PER_USD = 1_000_000_000;

    /** "0.046125000" (USD decimal string) -> 46125000 */
    public static function usdToNano(string $usd): int
    {
        return (int) bcmul($usd, (string) self::NANO_PER_USD, 0);
    }

    /** 46125000 -> "0.046125000" */
    public static function nanoToUsd(int $nano, int $decimals = 9): string
    {
        $usd = bcdiv((string) $nano, (string) self::NANO_PER_USD, 9);

        return $decimals === 9 ? $usd : bcadd($usd, '0', $decimals);
    }

    /**
     * For display only: "$0.0462" (4 decimals, rounded up so we never show less than we charge).
     * Amounts under $0.0001 show as "<$0.0001".
     */
    public static function format(int $nano, int $decimals = 4): string
    {
        if ($nano === 0) {
            return '$0.00';
        }
        $sign = $nano < 0 ? '-' : '';
        $abs = abs($nano);
        $step = intdiv(self::NANO_PER_USD, 10 ** $decimals);
        if ($abs < $step) {
            return $sign.'<$'.bcdiv('1', (string) (10 ** $decimals), $decimals);
        }
        $rounded = intdiv($abs + $step - 1, $step) * $step; // ceil to display step

        return $sign.'$'.bcdiv((string) $rounded, (string) self::NANO_PER_USD, $decimals);
    }
}
