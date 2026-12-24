<?php

use App\Enums\ContactMode;
use App\Enums\Identity\BotChatState;
use App\Models\ContactRequest;
use App\Models\ErasedSeekerLimit;
use App\Models\ErasureRequest;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DatabaseScan;
use Tests\Support\ErasureFixtures;
use Tests\Support\InitDataSigner;
use Tests\Support\RequestFixtures;

/*
 * A seeker's erasure is no way around his limits: the same Telegram account coming back finds the requests of that
 * Asia/Tashkent day counted until midnight, and the flats of an owner who closed them to him closed for 30 days, for a
 * request and for the number alike. HOMI keeps only the ledger's hash of the account for it.
 */

beforeEach(function (): void {
    // Noon in Tashkent: the day ends at 19:00 UTC.
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    Storage::fake('tmp');
    config([
        'erasure.subject_key' => ErasureFixtures::KEY,
        'erasure.ledger_disk' => 'erasure-ledger',
        'owner.limits.requests.burst' => 100,
    ]);
    $this->owner = User::factory()->create();
    RequestFixtures::listing(['number' => 10000001], $this->owner);
    RequestFixtures::listing(['number' => 10000002, 'contact_mode' => ContactMode::Phone], $this->owner);
    RequestFixtures::listing(['number' => 10000003]);
    RequestFixtures::listing(['number' => 10000004]);
});

/** Erases the account and signs the same Telegram user in again. */
function eslComeBack(User $seeker): User
{
    app(ErasureService::class)->erase($seeker, 'bot');

    return eslSignIn();
}

/** The Telegram user of `RequestFixtures::seeker()` signs in, writes to the bot and is the caller from now on. */
function eslSignIn(): User
{
    test()->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())])->assertOk();
    $user = User::query()->where('telegram_user_id', InitDataSigner::TELEGRAM_USER_ID)->sole();
    $user->forceFill(['bot_chat_state' => BotChatState::Active])->save();
    Sanctum::actingAs($user, ['app:read', 'app:write']);

    return $user;
}

function eslRequest(User $seeker, int $number): TestResponse
{
    return test()->postJson("/api/v1/listings/{$number}/contact-request", RequestFixtures::body($seeker));
}

/** The seeker's requests at these times, each on a listing of its own. */
function eslRequested(User $seeker, CarbonImmutable ...$times): void
{
    foreach ($times as $time) {
        ContactRequest::factory()->create(['seeker_id' => $seeker->id, 'created_at' => $time]);
    }
}

it('counts the requests of the erasure\'s day until midnight in Tashkent, and none of the day before', function (): void {
    config(['owner.limits.requests.day' => 3]);
    $seeker = RequestFixtures::seeker();
    eslRequested($seeker, now()->subHours(13)->toImmutable(), now()->subHours(2)->toImmutable(), now()->subHour()->toImmutable());

    $returning = eslComeBack($seeker);

    eslRequest($returning, 10000003)->assertCreated();
    eslRequest($returning, 10000004)->assertTooManyRequests()->assertJsonPath('reason', 'requests_day');

    $this->travelTo(CarbonImmutable::parse('2026-12-04 19:00:00', 'UTC'));
    eslRequest($returning, 10000004)->assertCreated();
});

it('adds up the requests of two erasures of one day', function (): void {
    config(['owner.limits.requests.day' => 4]);
    $seeker = RequestFixtures::seeker();
    eslRequested($seeker, now()->subHour()->toImmutable(), now()->subHour()->toImmutable());

    $second = eslComeBack($seeker);
    eslRequested($second, now()->toImmutable());
    $third = eslComeBack($second);

    eslRequest($third, 10000003)->assertCreated();
    eslRequest($third, 10000004)->assertTooManyRequests()->assertJsonPath('reason', 'requests_day');
});

it('keeps an owner\'s flats closed to the returning seeker for 30 days, for a request and for the number, and no other\'s', function (): void {
    $seeker = RequestFixtures::seeker();
    OwnerSeekerBlock::factory()->create(['owner_id' => $this->owner->id, 'seeker_id' => $seeker->id]);

    $returning = eslComeBack($seeker);

    eslRequest($returning, 10000003)->assertCreated();

    foreach ([0, 30 * 86_400 - 1] as $seconds) {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC')->addSeconds($seconds));
        eslRequest($returning, 10000001)->assertConflict()->assertJsonPath('code', 'request_closed');
        $this->postJson('/api/v1/listings/10000002/contact')->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
    }

    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC')->addDays(30));
    eslRequest($returning, 10000001)->assertCreated();
    $this->postJson('/api/v1/listings/10000002/contact')->assertOk();
});

it('keeps an owner\'s block through a second erasure, with the end of the first', function (): void {
    $seeker = RequestFixtures::seeker();
    OwnerSeekerBlock::factory()->create(['owner_id' => $this->owner->id, 'seeker_id' => $seeker->id]);
    $second = eslComeBack($seeker);
    $this->travel(20)->days();

    $third = eslComeBack($second);

    eslRequest($third, 10000001)->assertConflict()->assertJsonPath('code', 'request_closed');
    $this->travel(10)->days();
    eslRequest($third, 10000001)->assertCreated();
});

it('stores the ledger\'s hash, the id of its key and nothing else of the account', function (): void {
    $seeker = RequestFixtures::seeker();
    eslRequested($seeker, now()->subHour()->toImmutable());
    OwnerSeekerBlock::factory()->create(['owner_id' => $this->owner->id, 'seeker_id' => $seeker->id]);

    app(ErasureService::class)->erase($seeker, 'bot');

    $hash = ErasureRequest::query()->sole()->subject_hash;
    expect(ErasedSeekerLimit::query()->orderByRaw('owner_id is null desc')->get()->map(fn (ErasedSeekerLimit $row): array => [$row->subject_hash, $row->key_id, $row->owner_id, $row->requests, $row->expires_at->getTimestamp()])->all())
        ->toBe([
            [$hash, SubjectKey::keyId(), null, 1, CarbonImmutable::parse('2026-12-04 19:00:00', 'UTC')->getTimestamp()],
            [$hash, SubjectKey::keyId(), $this->owner->id, null, now()->addDays(30)->getTimestamp()],
        ])
        ->and(DatabaseScan::find([InitDataSigner::TELEGRAM_USER_ID]))->toBe([]);
});

it('refuses a request and a number while the key is unusable, instead of forgetting the limits', function (): void {
    $seeker = RequestFixtures::seeker();
    OwnerSeekerBlock::factory()->create(['owner_id' => $this->owner->id, 'seeker_id' => $seeker->id]);
    $returning = eslComeBack($seeker);
    config(['contacts.call_link_signing_key' => str_repeat('c', 32)]);
    app()->detectEnvironment(fn (): string => 'staging');

    // With the key, staging answers as everywhere: what follows is the key's doing alone.
    eslRequest($returning, 10000001)->assertConflict()->assertJsonPath('code', 'request_closed');
    $this->postJson('/api/v1/listings/10000002/contact')->assertNotFound()->assertJsonPath('code', 'contact_unavailable');

    config(['erasure.subject_key' => '']);

    eslRequest($returning, 10000001)->assertServiceUnavailable()->assertJsonPath('code', 'source_unavailable');
    $this->postJson('/api/v1/listings/10000002/contact')->assertServiceUnavailable()->assertJsonPath('code', 'source_unavailable');

    expect(ContactRequest::query()->count())->toBe(0);
});

it('forgets an owner\'s blocks with the owner', function (): void {
    ErasedSeekerLimit::factory()->create(['owner_id' => $this->owner->id]);
    $other = ErasedSeekerLimit::factory()->create();

    app(ErasureService::class)->erase($this->owner, 'bot');

    expect(ErasedSeekerLimit::query()->pluck('id')->all())->toBe([$other->id]);
});

it('keeps nothing for a user without a Telegram id, whom no return could meet', function (): void {
    $seeker = User::factory()->create(['telegram_user_id' => null]);
    eslRequested($seeker, now()->subHour()->toImmutable());
    OwnerSeekerBlock::factory()->create(['owner_id' => $this->owner->id, 'seeker_id' => $seeker->id]);

    app(ErasureService::class)->erase($seeker, 'bot');

    expect(ErasedSeekerLimit::query()->count())->toBe(0);
});

it('keeps the limits again when the erasure is replayed on a restored copy', function (): void {
    config(['owner.limits.requests.day' => 1]);
    $seeker = RequestFixtures::seeker();
    eslRequested($seeker, now()->subHour()->toImmutable());
    OwnerSeekerBlock::factory()->create(['owner_id' => $this->owner->id, 'seeker_id' => $seeker->id]);
    $dumpedAt = now()->toIso8601String();
    $dump = DatabaseScan::copy();
    $this->travel(1)->minutes();
    app(ErasureService::class)->erase($seeker, 'bot');
    DatabaseScan::restore($dump);

    $this->artisan('privacy:replay-erasures', ['--since' => $dumpedAt])->expectsOutputToContain('1 users erased again')->assertSuccessful();
    $returning = eslSignIn();

    eslRequest($returning, 10000003)->assertTooManyRequests()->assertJsonPath('reason', 'requests_day');
    eslRequest($returning, 10000001)->assertConflict()->assertJsonPath('code', 'request_closed');
});
