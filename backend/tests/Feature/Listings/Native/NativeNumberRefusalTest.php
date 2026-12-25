<?php

use App\Enums\ContactMode;
use App\Enums\OwnerListingStatus;
use App\Events\Listings\ListingWithdrawn;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use App\Models\ListingVote;
use App\Models\User;
use App\Services\Listings\TakedownMarks;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\NativeListings;
use Tests\Support\RequestFixtures;

/*
 * One neutral refusal: the native numbers are sequential, so no endpoint that takes a listing number may tell a held,
 * withdrawn, purged, taken-down or never published listing, or any listing while `owner.public` is off, from a number
 * nobody has. The deletes that clear the caller's own lists answer alike for every number.
 */

const REFUSED_NUMBER = 10000701;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    NativeListings::onLegacy();
    Event::fake([ListingWithdrawn::class, OwnerListingWithdrawn::class]);
    Queue::fake([RepeatTakedownFanOut::class]);
    $this->seeker = RequestFixtures::seeker();
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
});

/** Puts the number into the state, in the way the state is reached outside the tests where a command makes it. */
function refusedListing(string $state): void
{
    if ($state === 'unknown') {
        return;
    }

    $listing = RequestFixtures::listing(['number' => REFUSED_NUMBER, 'contact_mode' => ContactMode::Phone, ...match ($state) {
        'never published' => ['status' => OwnerListingStatus::Draft, 'published_at' => null],
        'held on its first publish' => ['status' => OwnerListingStatus::Paused, 'published_at' => null, 'held_at' => now(), 'hold_reason' => 'check_agent'],
        'purged' => ['status' => OwnerListingStatus::Removed, 'left_feed_at' => now()->subDays(91), 'purged_at' => now()],
        default => [],
    }]);
    OwnerListingPublished::dispatch($listing->id, REFUSED_NUMBER, 'first');

    match ($state) {
        'held' => test()->artisan('owner:hold', ['listing' => $listing->id, '--by' => 'op'])->assertSuccessful(),
        'withdrawn' => test()->artisan('owner:withdraw', ['listing' => $listing->id, '--reason' => 'fraud', '--by' => 'op'])->assertSuccessful(),
        // The mark alone, as `delivery:withdraw` left it before it refused native numbers.
        'taken down' => TakedownMarks::mark([REFUSED_NUMBER]),
        'switched off' => config(['owner.public' => false]),
        default => null,
    };
}

/**
 * Every call that resolves a listing number, with a body that is valid up to the lookup.
 *
 * @return array<string, array<string, mixed>> `METHOD path` as the route spells it => body
 */
function resolvingCalls(User $seeker): array
{
    return [
        'GET listings/{number}' => [],
        'POST listings/{number}/contact' => [],
        'POST listings/{number}/translation' => ['lang' => 'en'],
        'POST listings/{number}/share' => [],
        'POST listings/{number}/contact-request' => RequestFixtures::body($seeker),
        'PUT favorites/{number}' => [],
        'PUT hidden/listings/{number}' => [],
        'PUT listings/{number}/blocked-author' => [],
        'POST listings/{number}/reports' => ['reason' => 'rented'],
        'DELETE listings/{number}/reports' => [],
    ];
}

/** The deletes that clear the caller's own rows and never look the listing up. */
const CLEARING_CALLS = ['DELETE favorites/{number}', 'DELETE hidden/listings/{number}', 'DELETE listings/{number}/blocked-author'];

it('knows every route that takes a listing number', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route): bool => str_starts_with($route->uri(), 'api/v1/') && str_contains($route->uri(), '{number}'))
        ->map(fn (RegisteredRoute $route): string => $route->methods()[0].' '.substr($route->uri(), strlen('api/v1/')))
        ->sort()->values()->all();

    expect($routes)->toBe(collect([...array_keys(resolvingCalls($this->seeker)), ...CLEARING_CALLS])->sort()->values()->all());
});

it('answers every call on a number a stranger may not know of as on an unknown one', function (string $state): void {
    refusedListing($state);
    $answers = [];

    foreach (['GET listings/{number}?preview=1' => [], ...resolvingCalls($this->seeker)] as $call => $body) {
        [$method, $path] = explode(' ', $call);
        $response = $this->json($method, '/api/v1/'.str_replace('{number}', (string) REFUSED_NUMBER, $path), $body);
        $answers[$call] = [$response->status(), $response->json()];
    }

    $refusal = [404, ['success' => false, 'message' => 'Listing not found.', 'code' => 'not_found']];

    expect($answers)->toEqual(array_map(fn (): array => $refusal, $answers))
        ->and(ListingVote::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['unknown', 'never published', 'held on its first publish', 'held', 'withdrawn', 'taken down', 'purged', 'switched off']);

it('clears the caller\'s lists with one answer for a listed, a held and an unknown number', function (string $state): void {
    refusedListing($state);
    $answers = [];

    foreach (CLEARING_CALLS as $call) {
        [$method, $path] = explode(' ', $call);
        $response = $this->json($method, '/api/v1/'.str_replace('{number}', (string) REFUSED_NUMBER, $path));
        $answers[$call] = [$response->status(), $response->status() === 204 ? null : $response->json('data')];
    }

    expect($answers)->toBe([
        'DELETE favorites/{number}' => [200, ['favorite' => false]],
        'DELETE hidden/listings/{number}' => [204, null],
        'DELETE listings/{number}/blocked-author' => [204, null],
    ]);
})->with(['listed', 'held', 'unknown']);
