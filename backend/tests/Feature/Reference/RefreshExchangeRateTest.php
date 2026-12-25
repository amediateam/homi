<?php

use App\Models\ExchangeRate;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;

/*
 * WP-96, `reference:refresh-rate`: the Central Bank's dollar rate, stored once a day. Whatever goes wrong, the stored
 * rate stays.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/** The bank's list with the dollar's fields changed; the shape of its answer of 2026-12-25. */
function bankRates(array $dollar = []): array
{
    return [
        ['id' => 1, 'Code' => '978', 'Ccy' => 'EUR', 'Nominal' => '1', 'Rate' => '13890.10', 'Date' => '26.12.2026'],
        ['id' => 2, 'Code' => '840', 'Ccy' => 'USD', 'Nominal' => '1', 'Rate' => '12150.50', 'Date' => '26.12.2026', ...$dollar],
    ];
}

function storedRate(float $rate = 12106.23, string $day = '2026-12-25'): void
{
    ExchangeRate::factory()->create(['rate' => $rate, 'rated_on' => $day]);
}

function rateNow(): array
{
    $rate = ExchangeRate::query()->sole();

    return [$rate->rate, $rate->rated_on->toDateString()];
}

it('stores the dollar of the bank\'s list and drops the built directories', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    $this->getJson('/api/v1/reference')->assertJsonPath('data.rates.usd_uzs', 12106.23);
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates())]);

    $this->artisan('reference:refresh-rate')->expectsOutputToContain('1 USD = 12150.5 UZS (2026-12-26).')->assertSuccessful();

    expect(rateNow())->toBe([12150.5, '2026-12-26']);
    $this->getJson('/api/v1/reference')->assertJsonPath('data.rates.usd_uzs', 12150.5);
    Http::assertSentCount(1);
});

it('stores the first rate, counted for one dollar', function (): void {
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates(['Nominal' => '10', 'Rate' => '121505.00']))]);

    $this->artisan('reference:refresh-rate')->assertSuccessful();

    expect(rateNow())->toBe([12150.5, '2026-12-26']);
});

it('keeps the stored rate when the answer is of no use', function (Closure $answer): void {
    storedRate();
    Log::spy();
    Http::fake(['https://cbu.uz/*' => $answer()]);

    $this->artisan('reference:refresh-rate')->expectsOutputToContain('The stored rate stays')->assertFailed();

    expect(rateNow())->toBe([12106.23, '2026-12-25']);
    Log::shouldHaveReceived('warning')->once();
})->with([
    'no answer' => [fn (): Closure => fn () => throw new ConnectionException('timed out')],
    'a server error' => [fn () => Http::response('', 500)],
    'a redirect' => [fn () => Http::response('', 302, ['Location' => 'https://elsewhere.homi.loc/'])],
    'not JSON' => [fn () => Http::response('<html></html>')],
    'no dollar' => [fn () => Http::response([['Ccy' => 'EUR', 'Nominal' => '1', 'Rate' => '13890.10', 'Date' => '26.12.2026']])],
    'a rate that is no number' => [fn () => Http::response(bankRates(['Rate' => 'n/a']))],
    'a rate of zero' => [fn () => Http::response(bankRates(['Rate' => '0']))],
    'no nominal' => [fn () => Http::response(bankRates(['Nominal' => '0']))],
    'a date that is none' => [fn () => Http::response(bankRates(['Date' => '31.02.2026']))],
    'an older day' => [fn () => Http::response(bankRates(['Date' => '24.12.2026']))],
    'a jump' => [fn () => Http::response(bankRates(['Rate' => '14600.00']))],
    'a fall' => [fn () => Http::response(bankRates(['Rate' => '9600.00']))],
]);

it('accepts a large change or an older day when the operator says so', function (): void {
    storedRate();
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates(['Rate' => '14600.00', 'Date' => '24.12.2026']))]);

    $this->artisan('reference:refresh-rate', ['--force' => true])->assertSuccessful();

    expect(rateNow())->toBe([14600.0, '2026-12-24']);
});

it('runs every morning in Tashkent, on one server, without overlapping', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'reference:refresh-rate'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('5 9 * * *')
        ->and($event->timezone)->toBe('Asia/Tashkent')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});
