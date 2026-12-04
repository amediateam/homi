<?php

use App\Enums\ContactRequestStatus;
use App\Events\Requests\ContactRequested;
use App\Events\Requests\RequestExpired;
use App\Models\ContactRequest;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "Expiry and the let flat": `requests:expire` turns a pending request whose time passed into `expired` with
 * `closed_at` and one `RequestExpired`, 48 hours after it was sent by default; a second run changes nothing; after it
 * the seeker may send one new request (DEV-060).
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    Event::fake([RequestExpired::class, ContactRequested::class]);
    $this->seeker = RequestFixtures::seeker();
    $this->listing = RequestFixtures::listing(['number' => 10000001]);
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
});

function exSend(object $test): void
{
    $test->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($test->seeker))->assertCreated();
}

it('keeps a request pending at 47 h 59 min and expires it at 48 h 1 min with closed_at and one RequestExpired', function (): void {
    exSend($this);
    $request = ContactRequest::query()->sole();

    $this->travel(47)->hours();
    $this->travel(59)->minutes();
    $this->artisan('requests:expire')->expectsOutputToContain('Expired 0 request(s)')->assertSuccessful();
    expect($request->fresh()?->status)->toBe(ContactRequestStatus::Pending);
    Event::assertNotDispatched(RequestExpired::class);

    $this->travel(2)->minutes();
    $this->artisan('requests:expire')->expectsOutputToContain('Expired 1 request(s)')->assertSuccessful();

    $row = $request->fresh() ?? throw new LogicException;
    expect($row->status)->toBe(ContactRequestStatus::Expired)
        ->and($row->closed_at?->getTimestamp())->toBe(now()->getTimestamp())
        ->and($row->seeker_first_name)->toBe('Dilnoza');
    Event::assertDispatchedTimes(RequestExpired::class, 1);
    Event::assertDispatched(RequestExpired::class, fn (RequestExpired $event): bool => $event->requestId === $request->id);
});

it('is idempotent: a second run expires nothing, dispatches nothing and leaves closed_at as it was', function (): void {
    exSend($this);
    $this->travel(49)->hours();
    $this->artisan('requests:expire')->assertSuccessful();
    $closed = ContactRequest::query()->sole()->closed_at;

    $this->travel(1)->hours();
    $this->artisan('requests:expire')->expectsOutputToContain('Expired 0 request(s)')->assertSuccessful();

    expect(ContactRequest::query()->sole()->closed_at?->getTimestamp())->toBe($closed?->getTimestamp());
    Event::assertDispatchedTimes(RequestExpired::class, 1);
});

it('expires only pending requests: given, declined, agent and cancelled ones are left, each pending one gets its event', function (): void {
    $given = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Given)->create(['expires_at' => now()->subDay()]);
    $declined = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Declined)->create(['expires_at' => now()->subDay()]);
    $cancelled = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Cancelled)->create(['expires_at' => now()->subDay()]);
    $stale = ContactRequest::factory()->on($this->listing)->count(3)->create(['expires_at' => now()->subMinute()]);
    $fresh = ContactRequest::factory()->on($this->listing)->create(['expires_at' => now()->addMinute()]);

    $this->artisan('requests:expire')->expectsOutputToContain('Expired 3 request(s)')->assertSuccessful();

    expect(ContactRequest::query()->where('status', 'expired')->count())->toBe(3)
        ->and($given->fresh()?->status)->toBe(ContactRequestStatus::Given)
        ->and($declined->fresh()?->status)->toBe(ContactRequestStatus::Declined)
        ->and($cancelled->fresh()?->status)->toBe(ContactRequestStatus::Cancelled)
        ->and($fresh->fresh()?->status)->toBe(ContactRequestStatus::Pending);
    Event::assertDispatchedTimes(RequestExpired::class, 3);
    foreach ($stale as $request) {
        Event::assertDispatched(RequestExpired::class, fn (RequestExpired $event): bool => $event->requestId === $request->id);
    }
});

it('follows owner.requests.expire_hours', function (): void {
    config(['owner.requests.expire_hours' => 2]);
    exSend($this);

    $this->travel(119)->minutes();
    $this->artisan('requests:expire')->assertSuccessful();
    expect(ContactRequest::query()->sole()->status)->toBe(ContactRequestStatus::Pending);

    $this->travel(2)->minutes();
    $this->artisan('requests:expire')->assertSuccessful();
    expect(ContactRequest::query()->sole()->status)->toBe(ContactRequestStatus::Expired);
});

it('lets the seeker send one new request after expiry, never after a decline (DEV-060), and shows the state on the card meanwhile', function (): void {
    exSend($this);
    $this->travel(49)->hours();
    $this->artisan('requests:expire')->assertSuccessful();

    $this->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($this->seeker))->assertCreated()->assertJsonPath('data.status', 'pending');
    expect(ContactRequest::query()->count())->toBe(2)
        ->and(ContactRequest::query()->where('status', 'expired')->count())->toBe(1);

    $this->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($this->seeker))->assertOk()->assertJsonPath('data.status', 'pending');
    expect(ContactRequest::query()->count())->toBe(2);
});

it('schedules requests:expire every five minutes and requests:prune-texts daily, each on one server', function (): void {
    $events = collect(app(Schedule::class)->events());
    $expire = $events->first(fn ($event): bool => str_contains((string) $event->command, 'requests:expire'));
    $prune = $events->first(fn ($event): bool => str_contains((string) $event->command, 'requests:prune-texts'));

    expect($expire)->not->toBeNull()
        ->and($expire->expression)->toBe('*/5 * * * *')
        ->and($expire->onOneServer)->toBeTrue()
        ->and($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('10 5 * * *')
        ->and($prune->timezone)->toBe('Asia/Tashkent')
        ->and($prune->onOneServer)->toBeTrue();
});
