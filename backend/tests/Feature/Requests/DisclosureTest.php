<?php

use App\Enums\ContactMode;
use App\Enums\ContactRequestStatus;
use App\Enums\OwnerListingStatus;
use App\Events\Listings\ContactDisclosed;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Listings\CallLinkService;
use App\Services\Listings\ContactDisclosure;
use App\Services\Listings\ContactService;
use App\Services\Sources\SourceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Finder\Finder;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "The card and the disclosure" (DEC-52): `POST /listings/{number}/contact` of a native number — a `request`-mode
 * listing gives its number only to the seeker whose request is `given`, counted by the quota and never refused by it;
 * `hidden` never; a `phone`-mode one like any listing, under the quota; a held, withdrawn or unlisted one never; with
 * `owner.public` off none. `NativeContact` is the only caller of `phoneForDisclosure()`.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    Event::fake([ContactDisclosed::class]);
    $this->seeker = RequestFixtures::seeker();
    $this->listing = RequestFixtures::listing(['number' => 10000001]);
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
});

function dcContact(int $number): TestResponse
{
    return test()->postJson("/api/v1/listings/{$number}/contact");
}

function dcGiven(object $test, ?OwnerListing $listing = null): ContactRequest
{
    return ContactRequest::factory()->on($listing ?? $test->listing)->status(ContactRequestStatus::Given)->create(['seeker_id' => $test->seeker->id]);
}

it('refuses a request-mode listing without a given request with 404 contact_unavailable, whatever the other statuses', function (?ContactRequestStatus $status): void {
    if ($status !== null) {
        ContactRequest::factory()->on($this->listing)->status($status)->create(['seeker_id' => $this->seeker->id]);
    }

    dcContact(10000001)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');

    Event::assertNotDispatched(ContactDisclosed::class);
})->with([
    'no request' => [null],
    'pending' => [ContactRequestStatus::Pending],
    'declined' => [ContactRequestStatus::Declined],
    'agent' => [ContactRequestStatus::Agent],
    'expired' => [ContactRequestStatus::Expired],
    'cancelled' => [ContactRequestStatus::Cancelled],
]);

it('gives the number through variant A to the seeker of a given request: E.164, its display and HOMI\'s call link', function (): void {
    dcGiven($this);

    $response = dcContact(10000001)->assertOk()->assertJsonPath('data.phone', '+998901234567')->assertJsonPath('data.phone_display', '+998 90 123-45-67');

    expect($response->json('data.call_url'))->toStartWith(CallLinkService::base().'/call/')->not->toContain('901234567')
        ->and($response->json('data.expires_at'))->toBe('2026-12-04T07:10:00+00:00');
    Event::assertDispatchedTimes(ContactDisclosed::class, 1);
});

it('gives the number to nobody else: another seeker, and the owner without a request', function (): void {
    dcGiven($this);
    $other = RequestFixtures::stranger();

    Sanctum::actingAs($other, ['app:read', 'app:write']);
    dcContact(10000001)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');

    Sanctum::actingAs(User::query()->findOrFail($this->listing->user_id), ['app:read', 'app:write']);
    dcContact(10000001)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
});

it('dispatches ContactDisclosed with origin native and the channel, and a legacy number with origin legacy', function (): void {
    dcGiven($this);

    dcContact(10000001)->assertOk();
    dcContact(100001)->assertOk();

    Event::assertDispatched(ContactDisclosed::class, fn (ContactDisclosed $event): bool => [$event->number, $event->channel, $event->origin] === [10000001, 'app', 'native']);
    Event::assertDispatched(ContactDisclosed::class, fn (ContactDisclosed $event): bool => [$event->number, $event->channel, $event->origin] === [100001, 'app', 'legacy']);
    expect(ContactDisclosed::NATIVE)->toBe('native')->and(ContactDisclosed::LEGACY)->toBe('legacy');
});

it('discloses for the bot channel too, with origin native', function (): void {
    dcGiven($this);

    $contact = app(ContactService::class)->disclose($this->seeker, 10000001, new SourceContext('ru', 'USD', $this->seeker), ContactService::BOT);

    expect($contact->phone)->toBe('+998901234567');
    Event::assertDispatched(ContactDisclosed::class, fn (ContactDisclosed $event): bool => [$event->channel, $event->origin] === ['bot', 'native']);
});

it('counts a given number against the quota and never refuses it: answered above the soft limit', function (): void {
    config(['contacts.soft_limit' => 1, 'contacts.hard_limit' => null]);
    dcGiven($this);

    dcContact(100001)->assertOk();
    dcContact(100002)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
    dcContact(10000001)->assertOk()->assertJsonPath('data.phone', '+998901234567');
    dcContact(10000001)->assertOk();
});

it('lets a given disclosure take a place of the day: with a soft limit of 2, a legacy number after a given one is the third', function (): void {
    config(['contacts.soft_limit' => 2, 'contacts.hard_limit' => null]);
    dcGiven($this);

    dcContact(100001)->assertOk();
    dcContact(10000001)->assertOk();
    dcContact(100002)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
});

it('gives the number of a given request on a day used up by an erasure, and refuses every other number after it', function (): void {
    config(['contacts.soft_limit' => 3, 'contacts.hard_limit' => 5]);
    dcGiven($this);
    app(ContactDisclosure::class)->exhaustToday($this->seeker);

    dcContact(100001)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
    dcContact(10000001)->assertOk()->assertJsonPath('data.phone', '+998901234567');
    dcContact(100001)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
});

it('refuses a hidden listing even with a given request', function (): void {
    $hidden = RequestFixtures::listing(['number' => 10000002, 'contact_mode' => ContactMode::Hidden]);
    dcGiven($this, $hidden);

    dcContact(10000002)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
    Event::assertNotDispatched(ContactDisclosed::class);
});

it('refuses a held, withdrawn, paused, rented or removed native listing even with a given request, a held or withdrawn one as an unknown number', function (string $state, string $code): void {
    $closed = RequestFixtures::listing(['number' => 10000002]);
    dcGiven($this, $closed);

    match ($state) {
        'held' => $closed->forceFill(['held_at' => now()])->save(),
        'withdrawn' => $closed->forceFill(['withdrawn_at' => now()])->save(),
        'paused' => $closed->forceFill(['status' => OwnerListingStatus::Paused])->save(),
        'rented' => $closed->forceFill(['status' => OwnerListingStatus::Rented])->save(),
        'removed' => $closed->forceFill(['status' => OwnerListingStatus::Removed])->save(),
    };

    dcContact(10000002)->assertNotFound()->assertJsonPath('code', $code);
})->with([
    ['held', 'not_found'], ['withdrawn', 'not_found'],
    ['paused', 'contact_unavailable'], ['rented', 'contact_unavailable'], ['removed', 'contact_unavailable'],
]);

it('refuses a listing without a confirmed number, and answers an unknown native number 404 not_found', function (): void {
    $bare = OwnerListing::factory()->active()->create(['number' => 10000002]);
    dcGiven($this, $bare);

    dcContact(10000002)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
    dcContact(10000999)->assertNotFound()->assertJsonPath('code', 'not_found');
});

it('discloses a phone-mode listing like any listing, without a request and under the quota', function (): void {
    config(['contacts.soft_limit' => 1, 'contacts.hard_limit' => null]);
    RequestFixtures::listing(['number' => 10000002, 'contact_mode' => ContactMode::Phone]);
    RequestFixtures::listing(['number' => 10000003, 'contact_mode' => ContactMode::Phone]);

    dcContact(10000002)->assertOk()->assertJsonPath('data.phone', '+998901234567');
    dcContact(10000003)->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
    dcContact(10000002)->assertOk();
    Event::assertDispatched(ContactDisclosed::class, fn (ContactDisclosed $event): bool => $event->number === 10000002 && $event->origin === 'native');
});

it('closes the seeker\'s side of every native number while owner.public is off, and opens it again: a given number is disclosed once the switch is on', function (): void {
    dcGiven($this);
    RequestFixtures::listing(['number' => 10000002, 'contact_mode' => ContactMode::Phone]);
    config(['owner.public' => false]);

    dcContact(10000001)->assertNotFound()->assertJsonPath('code', 'not_found');
    dcContact(10000002)->assertNotFound()->assertJsonPath('code', 'not_found');
    Event::assertNotDispatched(ContactDisclosed::class);

    config(['owner.public' => true]);
    dcContact(10000001)->assertOk()->assertJsonPath('data.phone', '+998901234567');
    dcContact(10000002)->assertOk();
});

it('keeps phoneForDisclosure() to NativeContact: no other file of app/ calls it', function (): void {
    $callers = [];

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
        if (preg_match('/->phoneForDisclosure\(/', $file->getContents()) === 1) {
            $callers[] = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
        }
    }

    expect($callers)->toBe(['app/Services/Requests/NativeContact.php']);
});
