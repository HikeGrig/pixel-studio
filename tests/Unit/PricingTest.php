<?php

use App\Services\Pixelforge\Pricing;
use App\Support\Money;

function pricingTable(): array
{
    return json_decode(file_get_contents(__DIR__.'/../fixtures/pricing.json'), true);
}

it('computes the exact provider cost of the succeeded example in the docs', function () {
    $usage = ['input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 3184];
    $cost = Pricing::providerCostNano($usage, pricingTable()['rates']);
    // (12*5 + 765*10 + 6450*40 + 3184*12.5) / 1M = 0.305510 USD
    expect(Money::nanoToUsd($cost))->toBe('0.305510000');
});

it('matches the docs worked example for the maximum cost', function () {
    $prompt = str_repeat('a', 400);
    $e = (new Pricing(pricingTable()))->estimate($prompt, '1536x1024', 'high', 2);
    expect($e['max_tokens'])->toBe(['input_text_tokens' => 115, 'input_image_tokens' => 1530, 'output_tokens' => 6450, 'reasoning_tokens' => 8000])
        ->and(Money::nanoToUsd($e['provider_max_nano']))->toBe('0.373875000')
        ->and(Money::nanoToUsd($e['user_max_nano']))->toBe('0.467343750'); // +25%
});

it('rounds the marked-up price up to a whole nanodollar, never down', function () {
    expect(Pricing::userPriceFor(1, 25))->toBe(2)          // 1.25 -> 2
        ->and(Pricing::userPriceFor(4, 25))->toBe(5)       // exact
        ->and(Pricing::userPriceFor(305510000, 25))->toBe(381887500);
});

it('keeps fractions of a cent exact (no float drift over many generations)', function () {
    $rates = pricingTable()['rates'];
    $one = Pricing::providerCostNano(['input_text_tokens' => 1], $rates); // $0.000005
    $sum = 0;
    for ($i = 0; $i < 100000; $i++) {
        $sum += $one;
    }
    expect(Money::nanoToUsd($sum))->toBe('0.500000000');
});

it('counts prompt characters, not bytes', function () {
    $e = (new Pricing(pricingTable()))->estimate('ամառ', '1024x1024', 'low', 0); // 4 Armenian chars, 8 bytes
    expect($e['typical_tokens']['input_text_tokens'])->toBe(1);
});
