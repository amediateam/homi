<?php

use App\Jobs\Privacy\EraseUserFromBot;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;

it('has bounded attempts and encrypts its chat information', function (): void {
    $job = new EraseUserFromBot(42, 1000, 300, 'ru');

    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([10, 60])
        ->and($job->timeout)->toBe(55)
        ->and($job->uniqueId())->toBe('42')
        ->and($job->uniqueFor)->toBe(300);
});
