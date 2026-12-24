<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Events\Listings\ListingWithdrawn;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\BotListingMessage;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Models\OperatorAction;
use App\Models\OwnerListing;
use App\Models\Radar;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\RadarMatcher;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\TakedownListingSource;
use App\Services\Listings\TakedownMarks;
use App\Services\Personal\VoteDetectors;
use App\Services\Sources\Data\ListingSummary;
use App\Telegram\Callbacks\CallbackCodec;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    Event::fake([ListingWithdrawn::class]);
    $this->user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
    Feature::globally()->deactivate(VoteDetectors::RENTED);
});

function takeDownListing(int $number = 100001, bool $restore = false): void
{
    test()->artisan('delivery:withdraw', ['number' => (string) $number, '--by' => 'operator-test', '--reason' => 'author request', '--restore' => $restore])->assertSuccessful();
}

it('leaves a taken-down listing out of the feed with the rented detector off', function (): void {
    $url = '/api/v1/listings?city=tashkent&deal=rent_long&limit=50';
    expect(array_column($this->getJson($url)->assertOk()->json('data'), 'number'))->toContain(100001);

    takeDownListing();

    expect(array_column($this->getJson($url)->assertOk()->json('data'), 'number'))->not->toContain(100001);
});

it('leaves a taken-down listing off the map and subtracts its point', function (): void {
    $url = '/api/v1/listings/map?city=tashkent&deal=rent_long';
    $before = $this->getJson($url)->assertOk()->json('data');
    expect(array_column($before['points'], 'number'))->toContain(100001);

    takeDownListing();

    $after = $this->getJson($url)->assertOk()->json('data');
    expect(array_column($after['points'], 'number'))->not->toContain(100001)
        ->and($after['with_point'])->toBe($before['with_point'] - 1);
});

it('returns not found for a taken-down full card and preview', function (): void {
    $this->getJson('/api/v1/listings/100001')->assertOk();

    takeDownListing();

    $this->getJson('/api/v1/listings/100001')->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->getJson('/api/v1/listings/100001?preview=1')->assertNotFound()->assertJsonPath('code', 'not_found');
});

it('returns not found for a taken-down contact, including a native listing marked by an earlier release', function (): void {
    $this->postJson('/api/v1/listings/100001/contact')->assertOk();

    takeDownListing();
    $this->postJson('/api/v1/listings/100001/contact')->assertNotFound()->assertJsonPath('code', 'not_found');

    $native = OwnerListing::factory()->active()->create();
    TakedownMarks::mark([(int) $native->number]);
    $this->postJson("/api/v1/listings/{$native->number}/contact")->assertNotFound()->assertJsonPath('code', 'not_found');
});

it('hides a translation even after it was cached', function (): void {
    $url = '/api/v1/listings/100001/translation';
    $headers = ['Accept-Language' => 'uz'];
    $this->postJson($url, [], $headers)->assertOk();

    takeDownListing();

    $this->postJson($url, [], $headers)->assertNotFound()->assertJsonPath('code', 'not_found');
});

it('returns not found for share before calling Telegram', function (): void {
    $api = FakeBotApi::install();
    takeDownListing();

    $this->postJson('/api/v1/listings/100001/share')->assertNotFound()->assertJsonPath('code', 'not_found');

    $api->assertNothingSent();
});

it('omits a taken-down favourite', function (): void {
    $this->putJson('/api/v1/favorites/100001')->assertSuccessful();
    expect(array_column($this->getJson('/api/v1/favorites')->assertOk()->json('data'), 'number'))->toContain(100001);

    takeDownListing();

    $this->getJson('/api/v1/favorites')->assertOk()->assertJsonPath('data', []);
});

it('omits a taken-down history entry', function (): void {
    $this->getJson('/api/v1/listings/100001')->assertOk();
    expect(array_column($this->getJson('/api/v1/history')->assertOk()->json('data'), 'number'))->toContain(100001);

    takeDownListing();

    $this->getJson('/api/v1/history')->assertOk()->assertJsonPath('data', []);
});

it('excludes taken-down listings from radar matching', function (): void {
    config(['radar.matching_enabled' => true, 'radar.require_chat' => false]);
    $set = RadarFilterSet::factory()->filters([])->create();
    $radar = Radar::factory()->for($this->user)->create(['filters' => $set->filters, 'filters_hash' => $set->filters_hash]);
    $matcher = app(RadarMatcher::class);
    $preview = ListingSummary::fromArray(ListingArrays::preview(['number' => 100001]));
    takeDownListing();

    expect($set->holds($radar))->toBeTrue();
    $matcher->fanOut($set, $preview);
    expect(RadarOutboxItem::query()->count())->toBe(0);

    takeDownListing(100001, restore: true);
    $matcher->fanOut($set, $preview);
    expect(RadarOutboxItem::query()->where('listing_number', 100001)->count())->toBe(1);
});

it('keeps the bot from opening a taken-down card by number', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $open = fn () => $factory->post($factory->callback(CallbackCodec::encode('ln', CallbackCodec::toBase36(100001), 'n'), 300))->assertOk();

    $open();

    expect(array_values(array_intersect($api->methods(), ['sendPhoto', 'sendMessage'])))->toHaveCount(1)
        ->and(BotListingMessage::query()->where('listing_number', 100001)->sole()->origin)->toBe(CardOrigin::Number);

    takeDownListing();
    $sent = count($api->calls());
    $open();

    expect(array_slice($api->methods(), $sent))->toBe(['answerCallbackQuery'])
        ->and(BotListingMessage::query()->where('listing_number', 100001)->count())->toBe(1);
});

it('keeps the bot from opening a taken-down card by deep link', function (): void {
    Bus::fake([RefreshWelcomeCounters::class]);
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $handoffs = fn (): int => count(array_filter($api->calls(), fn (array $call): bool => $call[0] === 'sendMessage'
        && str_contains((string) json_encode($call[1]['reply_markup'] ?? null, JSON_UNESCAPED_SLASHES), '?listing=100001')));

    $factory->post($factory->command('/start s_web--l100001'))->assertOk();

    expect($handoffs())->toBe(1);

    takeDownListing();
    $sent = count($api->calls());
    $factory->post($factory->command('/start s_web--l100001'))->assertOk();

    expect($handoffs())->toBe(1)
        ->and(count($api->calls()))->toBeGreaterThan($sent);
});

it('restores visibility and keeps independently rented marks and edited copies', function (): void {
    $mark = ListingMark::factory()->create(['listing_number' => 100001, 'rented_at' => now()]);
    $copy = BotListingMessage::factory()->create(['listing_number' => 100001, 'state' => CardMessageState::EditedTakedown]);
    takeDownListing();
    expect($mark->refresh()->taken_down_at)->not->toBeNull();
    $this->getJson('/api/v1/listings/100001')->assertNotFound();

    takeDownListing(100001, restore: true);

    $this->getJson('/api/v1/listings/100001')->assertOk();
    expect($mark->refresh()->taken_down_at)->toBeNull()
        ->and($mark->rented_at)->not->toBeNull()
        ->and($copy->refresh()->state)->toBe(CardMessageState::EditedTakedown);
    Event::assertDispatchedTimes(ListingWithdrawn::class, 1);
    Event::assertDispatched(ListingWithdrawn::class, fn (ListingWithdrawn $event): bool => $event->number === 100001 && $event->cause === 'takedown');
});

it('hides an alias of a taken-down survivor', function (): void {
    ListingRef::factory()->create(['listing_number' => 100002]);
    ListingRef::factory()->create(['listing_number' => 100001, 'merged_into' => 100002]);
    ListingMark::factory()->create(['listing_number' => 100002, 'taken_down_at' => now()]);

    expect(TakedownListingSource::isTakenDown(100001))->toBeTrue();
    $this->getJson('/api/v1/listings/100001')->assertNotFound()->assertJsonPath('code', 'not_found');
});

dataset('native member of a merged set', ['requested', 'survivor', 'other alias']);

/**
 * A merged set of three numbers, one of them an owner listing's.
 *
 * @return array{0: int, 1: int, 2: int} the number given, the survivor, another alias
 */
function mergedSetWithNative(string $nativeAt): array
{
    $native = ListingNumber::floor();
    [$number, $survivor, $alias] = match ($nativeAt) {
        'requested' => [$native, 100002, 100003],
        'survivor' => [100001, $native, 100003],
        'other alias' => [100001, 100002, $native],
    };
    ListingRef::factory()->create(['listing_number' => $survivor]);
    foreach ([$number, $alias] as $entry) {
        ListingRef::factory()->create(['listing_number' => $entry, 'merged_into' => $survivor]);
    }

    return [$number, $survivor, $alias];
}

it('refuses to restore an entire alias set that contains any native number', function (string $nativeAt): void {
    $set = mergedSetWithNative($nativeAt);
    $marks = collect($set)->map(fn (int $entry): ListingMark => ListingMark::factory()
        ->create(['listing_number' => $entry, 'taken_down_at' => now()]));

    $this->artisan('delivery:withdraw', ['number' => (string) $set[0], '--by' => 'operator-test', '--reason' => 'restore', '--restore' => true])
        ->expectsOutputToContain('php artisan owner:restore '.ListingNumber::floor().' --by=<name> --reason=<text>')
        ->assertExitCode(1);

    foreach ($marks as $mark) {
        $takenDown = $mark->taken_down_at;
        expect($mark->refresh()->taken_down_at?->equalTo($takenDown))->toBeTrue();
    }
    expect(OperatorAction::query()->count())->toBe(0);
    Event::assertNotDispatched(ListingWithdrawn::class);
})->with('native member of a merged set');

it('refuses to take a native number down, writes nothing and names the commands to use', function (string $nativeAt): void {
    Queue::fake([RepeatTakedownFanOut::class]);
    $native = ListingNumber::floor();
    [$number] = mergedSetWithNative($nativeAt);

    $this->artisan('delivery:withdraw', ['number' => (string) $number, '--by' => 'operator-test', '--reason' => 'author request'])
        ->expectsOutputToContain("Nothing changed: {$native} is an owner listing.")
        ->expectsOutputToContain("php artisan owner:hold {$native} --by=<name>")
        ->expectsOutputToContain("php artisan owner:withdraw {$native} --by=<name> --reason=<text>")
        ->assertExitCode(1);

    expect(ListingMark::query()->count())->toBe(0)
        ->and(OperatorAction::query()->count())->toBe(0);
    Event::assertNotDispatched(ListingWithdrawn::class);
    Queue::assertNothingPushed();
})->with('native member of a merged set');
