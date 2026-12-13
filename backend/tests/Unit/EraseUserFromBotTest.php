<?php

use App\Jobs\Privacy\EraseUserFromBot;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Carbon;

it('has bounded attempts and encrypts its chat information', function (): void {
    $job = new EraseUserFromBot(42, 1000, 300, 'ru');

    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([10, 60])
        ->and($job->timeout)->toBe(55)
        ->and($job->uniqueId())->toBe('42')
        ->and($job->uniqueFor)->toBe(290);
});

it('shortens the unique lock when acknowledging the confirmation uses the ten-second margin', function (): void {
    $now = Carbon::parse('2026-12-13 12:00:00');

    Carbon::withTestNow($now, function () use ($now): void {
        $job = new EraseUserFromBot(42, 1000, 300, 'ru', 'test-owner', $now->getTimestamp() + 285);

        expect($job->uniqueFor)->toBe(284);
    });
});
