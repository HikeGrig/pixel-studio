<?php

namespace App\Services\Pixelforge;

/**
 * Turns token counts into money, exactly, following https://pixelforge.promptedit.dev/docs#pricing.
 *
 * - Provider cost = sum(tokens_k * rate_k) / 1M, rates in USD per 1M tokens (decimal strings).
 *   In nanodollars: tokens * rate * 1000. With bcmath this is exact.
 * - User price = provider cost * (1 + markup), rounded UP to a whole nanodollar
 *   (we never undercharge; the rounding is at most $0.000000001 per generation).
 */
final class Pricing
{
    public const TOKEN_KEYS = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    /** @param array<string,mixed> $table the full GET /v1/pricing response */
    public function __construct(private readonly array $table, private readonly int $markupPercent = 25) {}

    public function rates(): array
    {
        return $this->table['rates'];
    }

    /**
     * @param  array<string,int>  $usage  token counts
     * @param  array<string,string>  $rates  USD per 1M tokens, as fixed on the generation
     */
    public static function providerCostNano(array $usage, array $rates): int
    {
        $total = '0';
        foreach (self::TOKEN_KEYS as $key) {
            $tokens = (string) (int) ($usage[$key] ?? 0);
            $rate = (string) ($rates[$key] ?? '0');
            // tokens * rate / 1_000_000 USD  ==  tokens * rate * 1000 nanodollars
            $total = bcadd($total, bcmul(bcmul($tokens, $rate, 12), '1000', 12), 12);
        }

        return self::ceilToInt($total);
    }

    public function userPriceNano(int $providerCostNano): int
    {
        return self::userPriceFor($providerCostNano, $this->markupPercent);
    }

    public static function userPriceFor(int $providerCostNano, int $markupPercent): int
    {
        // ceil(cost * (100 + markup) / 100) in integers
        return intdiv($providerCostNano * (100 + $markupPercent) + 99, 100);
    }

    /**
     * Estimate before submitting. Text and reasoning tokens are only known after completion,
     * so we return a typical value (estimated text tokens, middle of the reasoning range)
     * and a maximum (text +variance, reasoning max), which is what we hold from the balance.
     *
     * @return array{typical_tokens: array, max_tokens: array, provider_typical_nano: int, provider_max_nano: int, user_typical_nano: int, user_max_nano: int}
     */
    public function estimate(string $prompt, string $size, string $quality, int $referenceImages): array
    {
        $t = $this->table['tokens'];
        $chars = mb_strlen($prompt, 'UTF-8');
        $textEstimate = (int) ceil($chars / max(1, (int) $t['characters_per_text_token']));
        // upper bound of "within 15%": ceil(estimate * (1 + variance)), done in bcmath
        $textMax = self::ceilToInt(bcmul((string) $textEstimate, bcadd('1', (string) $t['text_token_variance'], 6), 6));

        $output = (int) $t['output'][$quality][$size];
        $reasoning = $t['reasoning'][$quality];
        $images = $referenceImages * (int) $t['per_reference_image'];

        $typical = [
            'input_text_tokens' => $textEstimate,
            'input_image_tokens' => $images,
            'output_tokens' => $output,
            'reasoning_tokens' => intdiv((int) $reasoning['min'] + (int) $reasoning['max'], 2),
        ];
        $max = [
            'input_text_tokens' => $textMax,
            'input_image_tokens' => $images,
            'output_tokens' => $output,
            'reasoning_tokens' => (int) $reasoning['max'],
        ];

        $providerTypical = self::providerCostNano($typical, $this->rates());
        $providerMax = self::providerCostNano($max, $this->rates());

        return [
            'typical_tokens' => $typical,
            'max_tokens' => $max,
            'provider_typical_nano' => $providerTypical,
            'provider_max_nano' => $providerMax,
            'user_typical_nano' => $this->userPriceNano($providerTypical),
            'user_max_nano' => $this->userPriceNano($providerMax),
        ];
    }

    private static function ceilToInt(string $decimal): int
    {
        $int = bcadd($decimal, '0', 0); // truncates toward zero
        if (bccomp($decimal, $int, 12) > 0) {
            $int = bcadd($int, '1', 0);
        }

        return (int) $int;
    }
}
