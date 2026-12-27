<?php

use App\Models\ChannelListing;
use App\Models\Source;
use App\Models\User;
use App\Services\Listings\ListingNumber;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\IntakeApi;
use Tests\Support\NativeListings;
use Tests\Support\RequestFixtures;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\travelTo;

/** The whole way of a channel's post (WP-102, WP-103): pushed, processed by the queue, read by a user, taken back. */
beforeEach(function (): void {
    Http::preventStrayRequests();
    travelTo('2026-12-27 12:00:00');
    config(['sources.native_stubs' => false, 'contacts.author_key_secret' => str_repeat('x', 32)]);
    expect(Artisan::call('reference:load'))->toBe(0);
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    Feature::globally()->activate('source.cities', ['everyone' => 'native']);
    NativeListings::onNative();
    Feature::flushCache();
    $this->source = Source::factory()->telegramUz()->create();
});

function asSeeker(): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::query()->first() ?? RequestFixtures::seeker(), ['app:read', 'app:write']);
}

it('brings a pushed post into the feed, the card and the contact, and takes it back', function (): void {
    $item = IntakeApi::intakeItem(['source_version' => 1]);
    IntakeApi::pushIntake($this->source, [$item])->assertAccepted()->assertJsonPath('data.0.status', 'accepted');
    $number = ChannelListing::query()->sole()->number;
    expect(ListingNumber::isNative($number))->toBeFalse();

    asSeeker();
    $feed = getJson('/api/v1/listings?city=tashkent&deal=rent_long')->assertOk()
        ->assertJsonPath('meta.source', 'native')->assertJsonPath('data.0.number', $number)->assertJsonPath('data.0.price.usd', 500);
    $card = getJson("/api/v1/listings/{$number}")->assertOk()->assertJsonPath('data.contact.has_phone', true);
    postJson("/api/v1/listings/{$number}/contact")->assertOk()->assertJsonPath('data.phone', '+998001234567');
    putJson("/api/v1/favorites/{$number}")->assertSuccessful();

    // Not one digit of the phone before the contact is asked for (DEC-52).
    foreach ([$feed, $card] as $answer) {
        expect(preg_replace('/\D/', '', (string) json_encode([$answer->json('data.author'), $answer->json('data.original'), $answer->json('data.contact')])))
            ->not->toContain('1234567');
        expect($answer->getContent())->not->toContain('123-45-67')->not->toContain('998001234567');
    }

    IntakeApi::pushIntake($this->source, [['event' => 'withdrawn', 'external_id' => $item['external_id'], 'source_version' => 2, 'lifecycle_status' => 'rented']], 'push-0002')
        ->assertAccepted();

    asSeeker();
    getJson('/api/v1/listings?city=tashkent&deal=rent_long')->assertOk()->assertJsonPath('data', []);
    getJson("/api/v1/listings/{$number}")->assertOk()->assertJsonPath('data.contact.has_phone', false)->assertJsonPath('data.original.text', null);
});

it('hides the other listings of an author a user blocked', function (): void {
    IntakeApi::pushIntake($this->source, [
        IntakeApi::intakeItem(['external_id' => 'a']),
        IntakeApi::intakeItem(['external_id' => 'b', 'rooms' => 3]),
        IntakeApi::intakeItem(['external_id' => 'c', 'contacts' => [['phone' => '+998007654321', 'role' => 'agent']]]),
    ])->assertAccepted();
    $numbers = ChannelListing::query()->orderBy('number')->pluck('number')->all();

    asSeeker();
    putJson("/api/v1/listings/{$numbers[0]}/blocked-author")->assertSuccessful();

    expect(array_column(getJson('/api/v1/listings?city=tashkent&deal=rent_long')->assertOk()->json('data'), 'number'))->toBe([$numbers[2]]);
});
