<?php

use App\Enums\Currency;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ExchangeRate;
use App\Models\OwnerListing;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;

/*
 * WP-96, `reference:refresh-rate`: the Central Bank's dollar rate, stored once a day. Whatever goes wrong, the stored
 * rate stays.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-26 10:00', 'Asia/Tashkent'));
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

it('keeps the stored rate when the answer is of no use', function (Closure $answer, string $reason): void {
    storedRate();
    Log::spy();
    Http::fake(['https://cbu.uz/*' => $answer()]);

    $this->artisan('reference:refresh-rate')->expectsOutputToContain("The stored rate stays: {$reason}")->assertFailed();

    expect(rateNow())->toBe([12106.23, '2026-12-25']);
    Log::shouldHaveReceived('warning')->once();
})->with([
    'no answer' => [fn (): Closure => fn () => throw new ConnectionException('timed out'), 'the bank did not answer'],
    'an error answer that broke off' => [fn (): Closure => fn () => throw new RequestException(new Response(new PsrResponse(502))), 'the bank did not answer'],
    'a server error' => [fn () => Http::response('', 500), 'the bank answered 500'],
    'a redirect' => [fn () => Http::response('', 302, ['Location' => 'https://elsewhere.homi.loc/']), 'the bank answered 302'],
    'an answer over the limit' => [fn () => Http::response(str_repeat(' ', 1_048_577).json_encode(bankRates())), 'the answer is too long'],
    'not JSON' => [fn () => Http::response('<html></html>'), 'the answer holds no usable dollar rate'],
    'no dollar' => [fn () => Http::response([['Ccy' => 'EUR', 'Nominal' => '1', 'Rate' => '13890.10', 'Date' => '26.12.2026']]), 'the answer holds no usable dollar rate'],
    'a rate that is no number' => [fn () => Http::response(bankRates(['Rate' => 'n/a'])), 'the answer holds no usable dollar rate'],
    'a rate of zero' => [fn () => Http::response(bankRates(['Rate' => '0'])), 'the answer holds no usable dollar rate'],
    'no nominal' => [fn () => Http::response(bankRates(['Nominal' => '0'])), 'the answer holds no usable dollar rate'],
    'a date that is none' => [fn () => Http::response(bankRates(['Date' => '31.02.2027'])), 'the answer holds no usable dollar rate'],
    'a day far ahead' => [fn () => Http::response(bankRates(['Date' => '28.12.2062'])), 'the answer is of 2062-12-28, too far ahead'],
    'an older day' => [fn () => Http::response(bankRates(['Date' => '24.12.2026'])), 'the answer is of 2026-12-24, older than the stored rate'],
    'a jump' => [fn () => Http::response(bankRates(['Rate' => '14600.00'])), '14600 is too far from the stored 12106.23'],
    'a fall' => [fn () => Http::response(bankRates(['Rate' => '9600.00'])), '9600 is too far from the stored 12106.23'],
]);

it('asks for no compression and breaks a transfer off past the limit', function (): void {
    $seen = [];
    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen = $options;

        return Http::response(bankRates());
    });

    $this->artisan('reference:refresh-rate')->assertSuccessful();

    expect($seen['decode_content'])->toBeFalse()
        ->and($seen['progress'](0, 1_048_576, 0, 0))->toBeFalse()
        ->and($seen['progress'](0, 1_048_577, 0, 0))->toBeTrue();
});

it('takes no day more than a week ahead, not on an empty table and not by force', function (array $options): void {
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates(['Date' => '03.01.2027']))]);

    $this->artisan('reference:refresh-rate', $options)->expectsOutputToContain('too far ahead')->assertFailed();

    expect(ExchangeRate::query()->count())->toBe(0);
})->with(['plain' => [[]], 'forced' => [['--force' => true]]]);

it('is not held back by a stored day no honest answer can have', function (): void {
    storedRate(day: '2062-12-28');
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates())]);

    $this->artisan('reference:refresh-rate')->assertSuccessful();

    expect(rateNow())->toBe([12150.5, '2026-12-26']);
});

it('takes a day up to a week ahead', function (): void {
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates(['Date' => '02.01.2027']))]);

    $this->artisan('reference:refresh-rate')->assertSuccessful();

    expect(rateNow())->toBe([12150.5, '2027-01-02']);
});

it('accepts a large change or an older day when the operator says so', function (): void {
    storedRate();
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates(['Rate' => '14600.00', 'Date' => '24.12.2026']))]);

    $this->artisan('reference:refresh-rate', ['--force' => true])->assertSuccessful();

    expect(rateNow())->toBe([14600.0, '2026-12-24']);
});

/** An owner listing in sums whose stored dollar price belongs to no current rate. */
function listingInSums(): OwnerListing
{
    return OwnerListing::factory()->active()->create(['price' => 121_505_000, 'currency' => Currency::Uzs, 'price_usd' => 1]);
}

function nativeRate(): void
{
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    Feature::flushCache();
}

it('reprices the owner listings at a changed rate', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    nativeRate();
    $listing = listingInSums();
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates())]);

    $this->artisan('reference:refresh-rate')->expectsOutputToContain('Repriced 1 listing(s).')->assertSuccessful();

    expect($listing->fresh()?->price_usd)->toBe(10000);
});

it('leaves the listings alone when the rate did not change', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    nativeRate();
    $listing = listingInSums();
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates(['Rate' => '12106.23']))]);

    $this->artisan('reference:refresh-rate')->doesntExpectOutputToContain('Repriced')->assertSuccessful();

    expect($listing->fresh()?->price_usd)->toBe(1)->and(rateNow())->toBe([12106.23, '2026-12-26']);
});

it('keeps the stored rate and says so when the listings cannot be repriced', function (): void {
    Exceptions::fake();
    // No city is loaded, so the native reference cannot answer.
    nativeRate();
    $listing = listingInSums();
    Http::fake(['https://cbu.uz/*' => Http::response(bankRates())]);

    $this->artisan('reference:refresh-rate')->expectsOutputToContain('the owner listings were not repriced')->assertSuccessful();

    expect(rateNow())->toBe([12150.5, '2026-12-26'])->and($listing->fresh()?->price_usd)->toBe(1);
    Exceptions::assertReported(SourceUnavailable::class);
});

it('runs three times each morning in Tashkent, on one server, without overlapping', function (string $time, bool $runs): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'reference:refresh-rate'));
    $this->travelTo(CarbonImmutable::parse("2026-12-26 {$time}", 'Asia/Tashkent'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('5 9-11 * * *')
        ->and($event->timezone)->toBe('Asia/Tashkent')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->isDue(app()))->toBe($runs);
})->with([
    'before the morning' => ['08:05', false],
    'the first read' => ['09:05', true],
    'the second' => ['10:05', true],
    'the last' => ['11:05', true],
    'after it' => ['12:05', false],
]);
