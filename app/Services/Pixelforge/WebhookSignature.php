<?php

namespace App\Services\Pixelforge;

final class WebhookSignature
{
    /** Header: "t=<unix>,v1=<hex hmac-sha256 of "<t>.<raw body>">" */
    public static function verify(string $payload, ?string $header, string $secret, int $tolerance, ?int $now = null): bool
    {
        if ($secret === '' || ! $header) {
            return false;
        }
        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$k][] = $v;
        }
        $t = (int) ($parts['t'][0] ?? 0);
        if ($t <= 0 || abs(($now ?? time()) - $t) > $tolerance) {
            return false; // missing or stale timestamp: stops replays
        }
        $expected = hash_hmac('sha256', $t.'.'.$payload, $secret);
        foreach ($parts['v1'] ?? [] as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }

    public static function sign(string $payload, string $secret, int $t): string
    {
        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, $secret);
    }
}
