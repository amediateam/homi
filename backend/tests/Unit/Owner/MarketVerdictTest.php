<?php

use App\Models\HarvestedMedian;
use App\Services\Owner\MarketVerdict;
use Tests\TestCase;

/* WP-84 part B; BR-API-059: `good` at −10 % or less, `same` within ±10 %, `null` above; `delta` as a fraction. */

uses(TestCase::class);

it('gives the tone and the delta of a price against the median', function (int $price, float $delta, ?string $tone): void {
    $verdict = MarketVerdict::for($price, new HarvestedMedian(['value_usd' => 1000]));

    expect($verdict['delta'])->toEqualWithDelta($delta, 1e-9)->and($verdict['tone'])->toBe($tone);
})->with([
    '−12 %' => [880, -0.12, 'good'],
    '−10 % exactly' => [900, -0.1, 'good'],
    '−9.9 %' => [901, -0.099, 'same'],
    '−5 %' => [950, -0.05, 'same'],
    'just below the median' => [999, -0.001, 'same'],
    'the median' => [1000, 0.0, 'same'],
    '+10 % exactly' => [1100, 0.1, 'same'],
    '+10.1 %' => [1101, 0.101, null],
    '+15 %' => [1150, 0.15, null],
]);
