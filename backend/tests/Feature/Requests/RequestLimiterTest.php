<?php

use App\Exceptions\Requests\RequestLimitReached;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ContactRequest;
use App\Models\OwnerSeekerBlock;
use App\Models\RequestBlock;
use App\Models\User;
use App\Services\Requests\RequestLimiter;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ErasureFixtures;
use Tests\Support\LockFailingStore;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "Limits": the three rules of a seeker's requests in the order of the table — a pause after three within ten
 * minutes (`requests_fast`), ten in a Tashkent day, thirty in the last seven times 24 hours — counted from
 * `contact_requests`, memoised in one cache entry per seeker, failing closed. The burst rule refuses the FOURTH request
 * (three requests within ten minutes have been made): the spec's Tests line says "third", its table says "3 requests
 * within 10 minutes", and the code follows the table.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    $this->seeker = RequestFixtures::seeker();
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
});

/** @return array<int, OwnerListing> the active native listings 10000001 … */
function rlListings(int $count): array
{
    return array_map(fn (int $n) => RequestFixtures::listing(['number' => 10000000 + $n]), range(1, $count));
}

/** @param  list<CarbonImmutable>  $times  rows of the seeker, each on a listing of its own */
function rlRows(User $seeker, array $times): void
{
    foreach ($times as $time) {
        ContactRequest::factory()->create(['seeker_id' => $seeker->id, 'created_at' => $time]);
    }
}

/** From here on the default cache store works but takes no lock. */
function rlBreakLocks(): void
{
    Cache::extend('lockfail', fn () => Cache::repository(new LockFailingStore));
    config(['cache.stores.lockfail' => ['driver' => 'lockfail']]);
    Cache::setDefaultDriver('lockfail');
}

function rlPost(object $test, int $number): TestResponse
{
    return $test->postJson("/api/v1/listings/{$number}/contact-request", RequestFixtures::body($test->seeker));
}

function rlRefused(TestResponse $response, string $reason, int $seconds): void
{
    $response->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertJsonPath('reason', $reason)->assertHeader('Retry-After', (string) $seconds);
}

it('pauses a seeker after three requests within ten minutes: the fourth is 429 requests_fast with the seconds until the oldest is ten minutes old', function (): void {
    rlListings(5);

    rlPost($this, 10000001)->assertCreated();
    $this->travel(1)->minutes();
    rlPost($this, 10000002)->assertCreated();
    $this->travel(1)->minutes();
    rlPost($this, 10000003)->assertCreated();
    $this->travel(1)->minutes();

    rlRefused(rlPost($this, 10000004), 'requests_fast', 420);
    expect(ContactRequest::query()->count())->toBe(3);

    $this->travel(6)->minutes();
    $this->travel(59)->seconds();
    rlRefused(rlPost($this, 10000004), 'requests_fast', 1);

    $this->travel(2)->seconds();
    rlPost($this, 10000004)->assertCreated();
    expect(ContactRequest::query()->count())->toBe(4);
});

it('refuses the eleventh request of a Tashkent day with the seconds to Tashkent midnight, and allows it after midnight', function (): void {
    rlListings(1);
    $midnight = now('Asia/Tashkent')->startOfDay();
    rlRows($this->seeker, array_map(fn (int $hour) => $midnight->addHours($hour)->utc(), range(1, 10)));

    rlRefused(rlPost($this, 10000001), 'requests_day', 43200);
    expect(ContactRequest::query()->count())->toBe(10);

    $this->travelTo(CarbonImmutable::parse('2026-12-04 23:59:59', 'Asia/Tashkent'));
    rlRefused(rlPost($this, 10000001), 'requests_day', 1);

    $this->travelTo(CarbonImmutable::parse('2026-12-05 00:00:00', 'Asia/Tashkent'));
    rlPost($this, 10000001)->assertCreated();
    expect(ContactRequest::query()->count())->toBe(11);
});

it('counts the day by the Tashkent calendar and not by UTC', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 13:00:00', 'Asia/Tashkent'));
    rlListings(1);
    rlRows($this->seeker, array_map(fn (int $minute) => CarbonImmutable::parse('2026-12-04 19:00:00', 'UTC')->addMinutes($minute * 20), range(0, 9)));

    rlRefused(rlPost($this, 10000001), 'requests_day', 39600);

    ContactRequest::query()->update(['created_at' => CarbonImmutable::parse('2026-12-04 18:30:00', 'UTC')]);
    Cache::flush();
    rlPost($this, 10000001)->assertCreated();
});

it('refuses the thirty-first request of seven times 24 hours with the seconds until the oldest leaves the window', function (): void {
    rlListings(2);
    rlRows($this->seeker, array_map(fn (int $hour) => now()->subDays(6)->subHours(20)->addHours($hour), range(0, 28)));

    rlPost($this, 10000001)->assertCreated();
    expect(ContactRequest::query()->count())->toBe(30);

    rlRefused(rlPost($this, 10000002), 'requests_week', 14400);

    $this->travel(3)->hours();
    $this->travel(59)->minutes();
    $this->travel(59)->seconds();
    rlRefused(rlPost($this, 10000002), 'requests_week', 1);

    $this->travel(2)->seconds();
    rlPost($this, 10000002)->assertCreated();
    expect(ContactRequest::query()->count())->toBe(31);
});

it('tests the rules in the order of the table: the pause before the day, the day before the week', function (): void {
    rlListings(1);
    rlRows($this->seeker, array_map(fn (int $hour) => now('Asia/Tashkent')->startOfDay()->addHours($hour)->utc(), range(1, 7)));
    rlRows($this->seeker, [now()->subMinutes(2), now()->subMinutes(3), now()->subMinutes(4)]);

    rlRefused(rlPost($this, 10000001), 'requests_fast', 360);

    ContactRequest::query()->where('created_at', '>', now()->subMinutes(10))->update(['created_at' => now()->subHours(3)]);
    Cache::flush();
    rlRefused(rlPost($this, 10000001), 'requests_day', 43200);

    rlRows($this->seeker, array_map(fn (int $day) => now()->subDays($day), array_merge(range(1, 6), range(1, 6), range(1, 6), [2, 3])));
    Cache::flush();
    expect(ContactRequest::query()->where('created_at', '>', now()->subDays(7))->count())->toBe(30);
    rlRefused(rlPost($this, 10000001), 'requests_day', 43200);
});

it('keeps a seeker\'s day and week after Cache::flush(): the counts come from the table', function (): void {
    rlListings(1);
    $midnight = now('Asia/Tashkent')->startOfDay();
    rlRows($this->seeker, array_map(fn (int $hour) => $midnight->addHours($hour)->utc(), range(1, 10)));

    rlRefused(rlPost($this, 10000001), 'requests_day', 43200);
    expect(Cache::has(RequestLimiter::key($this->seeker)))->toBeTrue();

    Cache::flush();
    expect(Cache::has(RequestLimiter::key($this->seeker)))->toBeFalse();
    rlRefused(rlPost($this, 10000001), 'requests_day', 43200);
    expect(ContactRequest::query()->count())->toBe(10);
});

it('memoises the times under requests:<user id>, and shares one counter with every caller of the class: a hit() forgets the memo', function (): void {
    $limiter = app(RequestLimiter::class);
    rlRows($this->seeker, [now()->subMinutes(5), now()->subMinutes(4)]);

    $limiter->check($this->seeker);
    expect(RequestLimiter::key($this->seeker))->toBe('requests:'.$this->seeker->id)
        ->and(Cache::get('requests:'.$this->seeker->id))->toHaveCount(2);

    rlRows($this->seeker, [now()->subMinute()]);
    $limiter->check($this->seeker);

    (new RequestLimiter)->hit($this->seeker);
    expect(Cache::has('requests:'.$this->seeker->id))->toBeFalse();

    try {
        $limiter->check($this->seeker);
        $failure = null;
    } catch (RequestLimitReached $failure) {
    }

    expect($failure)->toBeInstanceOf(RequestLimitReached::class)
        ->and($failure?->headers)->toBe(['Retry-After' => '300'])
        ->and(Cache::get('requests:'.$this->seeker->id))->toHaveCount(3);
});

it('reads the table afresh when asked: a stale memo does not hide a new row', function (): void {
    $limiter = app(RequestLimiter::class);
    rlRows($this->seeker, [now()->subMinutes(5), now()->subMinutes(4)]);
    $limiter->check($this->seeker);
    rlRows($this->seeker, [now()->subMinute()]);

    $limiter->check($this->seeker);

    expect(fn () => $limiter->check($this->seeker, fresh: true))->toThrow(RequestLimitReached::class);
});

it('fails closed with 503 source_unavailable when the cache cannot answer, logs one warning, never a 500, and writes no row', function (): void {
    rlListings(1);
    config(['logging.default' => 'null']);
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$warnings): void {
        if ($event->level === 'warning') {
            $warnings[] = $event->message.' '.json_encode($event->context);
        }
    });
    rlBreakLocks();

    $first = rlPost($this, 10000001)->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
    rlPost($this, 10000001)->assertStatus(503)->assertJsonPath('code', 'source_unavailable');

    expect(ContactRequest::query()->count())->toBe(0)
        ->and($first->getContent())->not->toContain('store is down')
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->not->toContain('store is down')->not->toContain((string) $this->seeker->telegram_user_id);
});

it('fails closed in the class too: SourceUnavailable when the store throws', function (): void {
    rlBreakLocks();

    expect(fn () => app(RequestLimiter::class)->check($this->seeker))->toThrow(SourceUnavailable::class);
});

it('logs one warning with the user id when three owners mark one seeker within 30 days, and blocks nobody', function (): void {
    // A real subject key: the stand-in key warns once per process, so the first test of a process to hash a mark
    // would count that warning too (order-dependent under --parallel).
    config(['logging.default' => 'null', 'erasure.subject_key' => ErasureFixtures::KEY]);
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$warnings): void {
        if ($event->level === 'warning') {
            $warnings[] = [$event->message, $event->context];
        }
    });
    $marks = array_map(function (): ContactRequest {
        return ContactRequest::factory()->create(['seeker_id' => $this->seeker->id, 'created_at' => now()->subHours(2)]);
    }, range(1, 4));

    foreach ($marks as $index => $request) {
        Sanctum::actingAs(User::query()->findOrFail($request->owner_id), ['app:read', 'app:write']);
        $this->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => 'reason_agent'])->assertOk()->assertJsonPath('data.status', 'agent');

        expect($warnings)->toHaveCount($index < 2 ? 0 : 1);
    }

    expect($warnings[0][1])->toMatchArray(['user_id' => $this->seeker->id, 'owners' => 3])
        ->and(OwnerSeekerBlock::query()->where('seeker_id', $this->seeker->id)->count())->toBe(4)
        ->and(RequestBlock::query()->count())->toBe(0);

    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
    rlListings(1);
    rlPost($this, 10000001)->assertCreated();
});
