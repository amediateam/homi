<?php

use App\Models\OperatorAction;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\TelegramPacer;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\EnvOverride;

beforeEach(function (): void {
    $this->travelTo(now()->startOfSecond());
    $this->pacer = app(TelegramPacer::class);
});

it('defaults invalid global rates and clamps whole rates while keeping one send per user', function (string $rate, int $expected): void {
    $config = EnvOverride::with('TELEGRAM_SEND_RATE_GLOBAL', $rate, fn (): array => EnvOverride::with(
        'TELEGRAM_SEND_RATE_PER_CHAT',
        '3',
        fn (): array => require config_path('telegram.php'),
    ));

    expect($config['pacing']['global_per_second'])->toBe($expected)
        ->and($config['pacing']['per_chat_per_second'])->toBe(1);
})->with([['', 25], ['not-a-number', 25], ['2.5', 25], ['true', 25], ['-4', 1], ['0', 1], ['0009', 9], ['50', 28]]);

it('reads the opt-in broadcast switch', function (string $value, bool $expected): void {
    $config = EnvOverride::with('TELEGRAM_BROADCAST_ENABLED', $value, fn (): array => require config_path('telegram.php'));

    expect($config['broadcast_enabled'])->toBe($expected);
})->with([['', false], ['false', false], ['true', true]]);

it('permits 25 distinct users and spaces the rest in bounded waves', function (): void {
    config(['telegram.pacing.max_release_seconds' => 2]);

    foreach (range(1, 25) as $userId) {
        expect($this->pacer->reserve($userId)->allowed)->toBeTrue();
    }

    foreach (range(26, 80) as $userId) {
        expect($this->pacer->reserve($userId)->retryIn)->toBe($userId <= 50 ? 1 : 2);
    }

    $this->travel(1)->seconds();
    expect($this->pacer->reserve(26)->allowed)->toBeTrue();
});

it('keeps a whole second between sends even across a clock second boundary', function (): void {
    config(['telegram.pacing.global_per_second' => 2, 'telegram.pacing.per_chat_per_second' => 3]);
    $start = now()->addMilliseconds(900);
    $this->travelTo($start);
    expect($this->pacer->reserve(1)->allowed)->toBeTrue()
        ->and($this->pacer->reserve(1)->allowed)->toBeFalse()
        ->and($this->pacer->reserve(2)->allowed)->toBeTrue();

    $this->travelTo($start->copy()->addMilliseconds(200));
    expect($this->pacer->reserve(1)->allowed)->toBeFalse()
        ->and($this->pacer->reserve(3)->allowed)->toBeFalse();

    $this->travelTo($start->copy()->addSecond());
    expect($this->pacer->reserve(1)->allowed)->toBeTrue();
});

it('keeps the longer Telegram pause and stops all chats until it expires', function (): void {
    $this->pacer->recordFailure(retryAfter: 3);
    $this->pacer->recordFailure(retryAfter: 1);
    expect($this->pacer->reserve(1)->retryIn)->toBe(3);

    $this->travel(2)->seconds();
    expect($this->pacer->reserve(2)->retryIn)->toBe(1);

    $this->travel(1)->seconds();
    expect($this->pacer->reserve(3)->allowed)->toBeTrue();
});

it('honors only the Telegram deadline when a 429 contends for the lock', function (): void {
    $botId = app(TelegramBotIdentity::class)->id();
    $lock = Cache::lock("tg:pace:lock:{$botId}", 5);
    expect($lock->get())->toBeTrue();

    try {
        $this->pacer->recordFailure(retryAfter: 3);
        $this->pacer->recordFailure(retryAfter: 1);
        expect($this->pacer->blocked()?->retryIn)->toBe(3);
    } finally {
        $lock->release();
    }

    $this->travel(2)->seconds();
    expect($this->pacer->reserve(1)->retryIn)->toBe(1);
    $this->travel(1)->seconds();
    expect($this->pacer->reserve(1)->allowed)->toBeTrue();
});

it('logs and counts one breaker opening and lets one probe close it', function (): void {
    Log::spy();

    foreach (range(1, 21) as $failure) {
        $this->pacer->recordFailure();
    }

    expect($this->pacer->reserve(1)->retryIn)->toBe(60)
        ->and(app(BotMetrics::class)->read('telegram_breaker_open_total'))->toBe(['_' => 1]);
    Log::shouldHaveReceived('warning')->once()->with('telegram.breaker.open', ['reason' => 'failure_threshold', 'count' => 20]);

    $this->travel(60)->seconds();
    $probe = $this->pacer->reserve(1);
    expect($probe->allowed)->toBeTrue()
        ->and($this->pacer->reserve(2)->allowed)->toBeFalse();

    $this->pacer->succeeded($probe);
    expect($this->pacer->reserve(2)->allowed)->toBeTrue();
});

it('counts a breaker failure even when another worker holds the reservation lock', function (): void {
    config(['telegram.pacing.breaker_threshold' => 2]);
    $this->pacer->recordFailure();

    $botId = app(TelegramBotIdentity::class)->id();
    $lock = Cache::lock("tg:pace:lock:{$botId}", 5);
    expect($lock->get())->toBeTrue();
    $this->pacer->recordFailure();
    $lock->release();

    expect($this->pacer->reserve(1)->cause)->toBe('breaker')
        ->and(app(BotMetrics::class)->read('telegram_breaker_open_total'))->toBe(['_' => 1]);
});

it('stops every reservation during an incident pause', function (): void {
    $pause = app(DeliveryPause::class);
    $pause->on();
    expect($this->pacer->reserve(1)->retryIn)->toBe(60);

    $pause->off();
    expect($this->pacer->reserve(1)->allowed)->toBeTrue();
});

it('sets and clears a shared incident pause from the console, with an audit row each', function (): void {
    $this->travelTo('2026-12-24 09:30:00');
    $this->artisan('delivery:pause on --by=op-one --reason=flood')
        ->expectsOutput('Delivery is paused.')->expectsOutput('Since 2026-12-24 09:30 UTC, by op-one.')->assertSuccessful();
    expect($this->pacer->reserve(1)->allowed)->toBeFalse();

    $this->travel(2)->hours();
    $this->artisan('delivery:pause on --by=op-two --reason=again')
        ->expectsOutput('Since 2026-12-24 09:30 UTC, by op-one.')->assertSuccessful();
    $this->artisan('delivery:pause')->expectsOutput('Delivery is paused.')->expectsOutput('Since 2026-12-24 09:30 UTC, by op-one.')->assertSuccessful();

    $this->artisan('delivery:pause off --by=op-two --reason=over')->expectsOutput('Delivery is enabled.')->assertSuccessful();
    $this->artisan('delivery:pause status')->expectsOutput('Delivery is enabled.')->assertSuccessful();

    expect($this->pacer->reserve(1)->allowed)->toBeTrue()
        ->and(OperatorAction::query()->orderBy('id')->get()->map(fn (OperatorAction $row): array => [$row->action, $row->subject, $row->operator, $row->reason])->all())->toBe([
            ['delivery.pause', 'delivery', 'op-one', 'flood'],
            ['delivery.pause', 'delivery', 'op-two', 'again'],
            ['delivery.resume', 'delivery', 'op-two', 'over'],
        ]);
});

it('neither pauses nor resumes without an operator and a reason', function (string $action, array $options): void {
    $pause = app(DeliveryPause::class);
    $action === 'off' ? $pause->on() : $pause->off();

    $this->artisan('delivery:pause', ['action' => $action, ...$options])
        ->expectsOutputToContain("Run: php artisan delivery:pause {$action} --by=")->assertExitCode(2);

    expect($pause->isOn())->toBe($action === 'off')
        ->and(OperatorAction::query()->count())->toBe(0);
})->with(['on', 'off'])->with([
    'neither' => [[]],
    'no reason' => [['--by' => 'op']],
    'no operator' => [['--reason' => 'flood']],
    'a blank operator' => [['--by' => ' ', '--reason' => 'flood']],
]);

it('keeps a pause of an earlier release, whose start nobody recorded', function (): void {
    Cache::forever('delivery:paused', true);

    $this->artisan('delivery:pause status')->expectsOutput('Delivery is paused.')->expectsOutput('Since when and by whom is not recorded.')->assertSuccessful();
    expect($this->pacer->reserve(1)->allowed)->toBeFalse();
});

it('pauses although the audit cannot be written, and does not resume then', function (): void {
    Schema::drop('operator_actions');

    $this->artisan('delivery:pause on --by=op --reason=flood')->expectsOutputToContain('the audit row was not written')->assertExitCode(1);
    expect(app(DeliveryPause::class)->isOn())->toBeTrue();

    $this->artisan('delivery:pause off --by=op --reason=over')->expectsOutputToContain('Nothing changed')->assertExitCode(1);
    expect(app(DeliveryPause::class)->isOn())->toBeTrue();
});

it('asks the database nothing about the pause on the way of a message', function (): void {
    app(DeliveryPause::class)->on('op');
    DB::enableQueryLog();
    $this->pacer->reserve(1);

    expect(DB::getQueryLog())->toBe([]);
});
