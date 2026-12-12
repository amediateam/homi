<?php

use App\Services\Delivery\PaceDecision;

it('turns a zero-second deferral into a delayed retry', function (): void {
    $decision = PaceDecision::defer(0, 'chat');

    expect($decision->allowed)->toBeFalse()->and($decision->retryIn)->toBe(1);
});
