<?php

use App\Services\Owner\NativeNumbers;

/*
 * WP-84, "Tables": the native numbers come from one PostgreSQL sequence from the floor of 10 000 000; concurrent
 * publishes never share a number. A number is never handed out twice, even when its transaction rolls back.
 */

it('starts at the native floor and never gives one number twice, also to concurrent callers', function (): void {
    $first = app(NativeNumbers::class)->next();

    $numbers = concurrently(array_fill(0, 6, static fn (): int => app(NativeNumbers::class)->next()));

    expect($first)->toBeGreaterThanOrEqual(10000000)
        ->and(array_unique($numbers))->toHaveCount(6)
        ->and(min($numbers))->toBeGreaterThan($first);
});
