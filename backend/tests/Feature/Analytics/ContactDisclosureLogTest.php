<?php

use App\Events\Listings\ContactDisclosed;
use App\Jobs\Analytics\CapturePostHogEvents;
use App\Models\ActionLogEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\LegacyListingsHttp;

/*
 * WP-47, DEC-52: every number HOMI gives out leaves one `contact_disclosed` row (`RecordContactDisclosure` on
 * `ContactDisclosed` of WP-43) with the listing number and the channel, never the number itself; a client cannot
 * write that name, and it never reaches PostHog. The listings are the legacy fixtures of WP-43: `100001` has a phone
 * (+998001234567), `100024` neither a phone nor a call link.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->user = User::factory()->telegram()->create();
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
    LegacyListingsHttp::fake();

    foreach (['card', 'contact'] as $method) {
        Feature::globally()->activate("source.listings.{$method}", ['everyone' => 'legacy']);
    }
});

it('writes one contact_disclosed row with the listing number and channel app for a 200 of POST /contact', function (): void {
    $this->postJson('/api/v1/listings/100001/contact')->assertOk()->assertJsonPath('data.phone', '+998001234567');

    $row = ActionLogEntry::query()->sole();

    expect([$row->user_id, $row->channel, $row->name, $row->props, $row->error_fingerprint])
        ->toBe([$this->user->id, 'app', 'contact_disclosed', ['listing_id' => 100001], null]);
});

it('keeps no digit run of the listing\'s phone in the row', function (): void {
    $this->postJson('/api/v1/listings/100001/contact')->assertOk();

    $raw = json_encode(DB::table('user_action_log')->get()->all());

    foreach (['998001234567', '001234567', '1234567', '45-67', '45 67'] as $digits) {
        expect($raw)->not->toContain($digits);
    }
});

it('records the channel of the event: bot for the bot\'s «Показать номер»', function (): void {
    ContactDisclosed::dispatch($this->user->id, 100001, 'bot', ContactDisclosed::LEGACY);

    expect(ActionLogEntry::query()->sole()->only(['channel', 'name', 'props']))
        ->toBe(['channel' => 'bot', 'name' => 'contact_disclosed', 'props' => ['listing_id' => 100001]]);
});

it('records nothing for a user who no longer exists or an unknown channel', function (): void {
    ContactDisclosed::dispatch($this->user->id + 1000, 100001, 'app', ContactDisclosed::LEGACY);
    ContactDisclosed::dispatch($this->user->id, 100001, 'web', ContactDisclosed::LEGACY);

    expect(ActionLogEntry::query()->count())->toBe(0);
});

it('writes no row when the contact is unavailable', function (): void {
    $this->postJson('/api/v1/listings/100024/contact')->assertNotFound()->assertJsonPath('code', 'contact_unavailable');

    expect(ActionLogEntry::query()->count())->toBe(0);
});

it('answers the name posted to POST /events 204, stores nothing and queues no capture', function (): void {
    Queue::fake();
    config(['analytics.forward_to_posthog' => true, 'analytics.posthog.host' => 'https://eu.i.posthog.com', 'analytics.posthog.project_key' => 'phc_test']);

    $this->postJson('/api/v1/events', ['name' => 'contact_disclosed', 'props' => ['listing_id' => 100001]])->assertNoContent();

    expect(ActionLogEntry::query()->count())->toBe(0);
    Queue::assertNotPushed(CapturePostHogEvents::class);
});

it('queues no capture for a disclosure, with forwarding on', function (): void {
    Queue::fake();
    config(['analytics.forward_to_posthog' => true, 'analytics.posthog.host' => 'https://eu.i.posthog.com', 'analytics.posthog.project_key' => 'phc_test']);

    $this->postJson('/api/v1/listings/100001/contact')->assertOk();

    expect(ActionLogEntry::query()->count())->toBe(1);
    Queue::assertNotPushed(CapturePostHogEvents::class);
});
