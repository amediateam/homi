<?php

use App\Enums\Privacy\PostHogDeletionStatus;
use App\Events\Privacy\UserErased;
use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Jobs\Analytics\CapturePostHogEvents;
use App\Jobs\Privacy\PurgeLateActionRows;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Jobs\Radar\DeliverRadarItems;
use App\Models\ActionLogEntry;
use App\Models\BotDigestSnapshot;
use App\Models\BroadcastRecipient;
use App\Models\ErasureRequest;
use App\Models\ListingMark;
use App\Models\ListingVote;
use App\Models\MediaFile;
use App\Models\MediaFileReference;
use App\Models\RadarDelivery;
use App\Models\RadarHideRule;
use App\Models\RadarOutboxItem;
use App\Models\Source;
use App\Models\User;
use App\Models\VoteDecision;
use App\Services\Listings\ContactDisclosure;
use App\Services\Listings\TranslationService;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use App\Services\Radar\FoundAskPolicy;
use App\Services\Radar\RadarSourceBudget;
use App\Services\Radar\RadarWriteLimit;
use App\Telegram\Handlers\FoundPoll;
use App\Telegram\Handlers\Subs\RadarRowMemo;
use App\Telegram\Handlers\UserQueryAnswer;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DatabaseScan;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeRadarSender;

/*
 * WP-47, "Erasure — the service the bot calls" (task KV-BE-050): one deletion procedure. The erased user is made with a
 * distinctive internal id and Telegram id, so the database-wide scan (`DatabaseScan::find()`, every column of every
 * table as text) can look for them and for the analytics id anywhere.
 */

const ERASED_ID = ErasureFixtures::USER_ID;
const ERASED_TELEGRAM_ID = ErasureFixtures::TELEGRAM_ID;
const ERASURE_KEY = ErasureFixtures::KEY;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    Storage::fake('tmp');
    config([
        'erasure.subject_key' => ERASURE_KEY,
        'erasure.ledger_disk' => 'erasure-ledger',
        'votes.thresholds.rented' => 2.0,
        'votes.min_voters.rented' => 2,
    ]);
});

/** @return array{user: User, other: User, voted: int, alone: MediaFile, shared: MediaFile} */
function erasureSubject(): array
{
    return ErasureFixtures::fullUser();
}

/** @return list<string|int> */
function erasedNeedles(User $user): array
{
    return ErasureFixtures::needles($user);
}

it('leaves nothing of a user with every Wave 1 relation anywhere in the database, and answers the rows per table', function (): void {
    Queue::fake();
    ['user' => $user, 'other' => $other, 'alone' => $alone, 'shared' => $shared] = erasureSubject();
    BotDigestSnapshot::factory()->for($user)->create(['chat_id' => $user->telegram_user_id, 'message_id' => 7001]);
    BroadcastRecipient::factory()->for($user)->create();
    Storage::disk('public')->put($alone->key, 'jpeg');

    $receipt = app(ErasureService::class)->erase($user, 'bot');

    expect(DatabaseScan::find(erasedNeedles($user)))->toBe([])
        ->and($receipt->tables)->toBe([
            'radar_outbox' => 1, 'radar_deliveries' => 1, 'radars' => 1, 'user_attributions' => 1, 'ad_clicks' => 1, 'bot_digest_snapshots' => 1, 'broadcast_recipients' => 1, 'bot_listing_messages' => 1, 'user_settings' => 1, 'owner_verifications' => 1, 'access_grants' => 1,
            'favorites' => 1, 'listing_views' => 1, 'hidden_listings' => 1, 'blocked_authors' => 1, 'listing_votes' => 1,
            'found_answers' => 1, 'sessions' => 0, 'user_action_log' => 2, 'personal_access_tokens' => 1, 'media_file_references' => 2,
            'support_threads' => 0, 'telegram_updates' => 0, 'owner_waitlist' => 1, 'bot_notices' => 0, 'contact_requests' => 2, 'owner_seeker_blocks' => 2,
            'erased_seeker_limits' => 0, 'request_blocks' => 1, 'owner_listings' => 1, 'users' => 1,
        ])
        ->and($receipt->subjectHash)->toBe(hash_hmac('sha256', (string) ERASED_TELEGRAM_ID, ERASURE_KEY))
        ->and(RadarHideRule::query()->count())->toBe(0)
        ->and(MediaFile::query()->find($alone->id))->toBeNull()
        ->and(Storage::disk('public')->exists($alone->key))->toBeFalse()
        ->and(MediaFile::query()->find($shared->id)?->uploaded_by)->toBeNull()
        ->and(MediaFileReference::query()->where('media_file_id', $shared->id)->count())->toBe(1)
        ->and(User::query()->find($other->id))->not->toBeNull()
        ->and(ListingVote::query()->where('user_id', $other->id)->count())->toBe(1);
});

it('writes one ledger row with the hash and no Telegram id, and one copy outside the database', function (): void {
    Queue::fake();
    ['user' => $user] = erasureSubject();

    $receipt = app(ErasureService::class)->erase($user, 'bot');

    $row = ErasureRequest::query()->sole();
    $files = Storage::disk('erasure-ledger')->allFiles();
    $object = json_decode((string) Storage::disk('erasure-ledger')->get($files[0]), true);
    expect($row->subject_hash)->toBe($receipt->subjectHash)
        ->and($row->source)->toBe('bot')
        ->and($row->blocked_at)->toBeNull()
        ->and($row->posthog_status)->toBe(PostHogDeletionStatus::Pending)
        ->and($row->posthog_pending)->toBe([$user->analytics_distinct_id])
        ->and(json_encode($row->getAttributes()))->not->toContain((string) ERASED_TELEGRAM_ID)->not->toContain($user->analytics_distinct_id)
        ->and($files)->toHaveCount(1)
        ->and(array_keys($object))->toBe(['kind', 'hash', 'mode', 'blocked', 'at', 'key_id', 'requests_blocked', 'marks', 'mac'])
        ->and($object)->toMatchArray(['kind' => 'user', 'hash' => $receipt->subjectHash, 'mode' => 'delete', 'blocked' => false]);
});

it('recounts the votes: a rented mark that depended on the user is removed with its decision', function (): void {
    Queue::fake();
    ['user' => $user, 'voted' => $voted] = erasureSubject();

    app(ErasureService::class)->erase($user, 'bot');

    expect(ListingMark::query()->find($voted)?->rented_at)->toBeNull()
        ->and(VoteDecision::query()->sole()->only(['subject', 'reason', 'voters', 'outcome']))->toBe(['subject' => (string) $voted, 'reason' => 'rented', 'voters' => 1, 'outcome' => 'unmarked']);
});

it('queues one PostHog deletion and the second pass a minute later, and dispatches UserErased with the hash only', function (): void {
    Queue::fake();
    Event::fake([UserErased::class]);
    ['user' => $user] = erasureSubject();

    $receipt = app(ErasureService::class)->erase($user, 'bot');

    Queue::assertPushed(RequestPostHogPersonDeletion::class, 1);
    Queue::assertPushed(RequestPostHogPersonDeletion::class, fn (RequestPostHogPersonDeletion $job): bool => $job->subjectHash === $receipt->subjectHash);
    Queue::assertPushed(PurgeLateActionRows::class, fn (PurgeLateActionRows $job): bool => $job->userId === ERASED_ID && $job->delay === 60);
    Event::assertDispatched(UserErased::class, fn (UserErased $event): bool => $event->subjectHash === $receipt->subjectHash && $event->source === 'bot');
});

it('is harmless a second time: no exception, the ledger as it was, and no second PostHog job while the first waits', function (): void {
    Queue::fake();
    ['user' => $user] = erasureSubject();
    $service = app(ErasureService::class);
    $service->erase($user, 'bot');
    $before = ErasureRequest::query()->sole()->getAttributes();

    $receipt = $service->erase($user, 'operator');

    expect(ErasureRequest::query()->sole()->getAttributes())->toBe($before)
        ->and(array_sum($receipt->tables))->toBe(0)
        ->and(Storage::disk('erasure-ledger')->allFiles())->toHaveCount(1);
    Queue::assertPushed(RequestPostHogPersonDeletion::class, 1);
});

it('lets a queued capture job of the erased user send nothing', function (): void {
    config(['analytics.posthog.host' => 'https://eu.i.posthog.com', 'analytics.posthog.project_key' => 'phc_test']);
    Http::fake();
    ['user' => $user] = erasureSubject();
    $job = new CapturePostHogEvents($user->id, [['event' => 'app_opened', 'uuid' => (string) Str::uuid7(), 'timestamp' => '2026-11-29T10:00:00.000Z', 'properties' => []]], (string) Str::uuid());
    Queue::fake();

    app(ErasureService::class)->erase($user, 'bot');
    app()->call([$job, 'handle']);

    Http::assertNothingSent();
});

it('removes by the second pass an action log row and a token written after the erasure', function (): void {
    Queue::fake();
    ['user' => $user] = erasureSubject();
    app(ErasureService::class)->erase($user, 'bot');

    $this->travel(10)->seconds();
    ActionLogEntry::factory()->create(['user_id' => ERASED_ID]);
    PersonalAccessToken::query()->forceCreate(['tokenable_type' => $user->getMorphClass(), 'tokenable_id' => ERASED_ID, 'name' => 'miniapp', 'token' => hash('sha256', 'late'), 'abilities' => '[]']);
    app()->call([new PurgeLateActionRows(ERASED_ID), 'handle']);

    expect(DatabaseScan::find(erasedNeedles($user)))->toBe([]);
});

it('lets a delivery job of the erased user send nothing and recreate nothing', function (): void {
    Queue::fake();
    config(['radar.matching_enabled' => true, 'radar.require_chat' => false]);
    $sender = FakeRadarSender::bind();
    ['user' => $user] = erasureSubject();
    $job = new DeliverRadarItems($user->id);

    app(ErasureService::class)->erase($user, 'bot');
    app()->call([$job, 'handle']);

    expect($sender->calls)->toBe([])
        ->and(RadarOutboxItem::query()->count())->toBe(0)
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('keeps the token and the media reference of a collector source with the same numeric id', function (): void {
    Queue::fake();
    $user = User::factory()->telegram()->create(['id' => 4242]);
    $source = Source::factory()->create(['id' => 4242]);
    $file = MediaFile::factory()->create();
    MediaFileReference::factory()->for($file)->heldBy($user)->create();
    MediaFileReference::factory()->for($file)->heldBy($source)->create();
    $user->createToken('miniapp');
    $source->createToken('collector');

    app(ErasureService::class)->erase($user, 'bot');
    app()->call([new PurgeLateActionRows(4242), 'handle']);

    expect(PersonalAccessToken::query()->sole()->tokenable_type)->toBe($source->getMorphClass())
        ->and(MediaFileReference::query()->sole()->owner_type->value)->toBe('source')
        ->and(MediaFile::query()->find($file->id))->not->toBeNull();
});

it('forgets the cache keys and limiter buckets of the user', function (): void {
    Queue::fake();
    ['user' => $user] = erasureSubject();
    $radar = $user->radars()->sole();
    $viewed = (int) $user->listingViews()->sole()->listing_number;
    $keys = [
        'access:decision:'.ERASED_ID, ContactDisclosure::key($user), ContactDisclosure::key($user, now()->subDay()), FoundAskPolicy::key($user),
        "radar:{$radar->id}:options", 'listing-opens:user:'.ERASED_ID.':'.$viewed,
        FoundPoll::marksKey(ERASED_ID), FoundPoll::openKey(ERASED_ID), RadarRowMemo::latestKey(ERASED_ID, $radar->id),
        UserQueryAnswer::dailyNoticeKey(ERASED_ID),
    ];
    $buckets = ['listing-opens:user:'.ERASED_ID, 'auth:user:'.ERASED_ID, 'no-access:user:'.ERASED_ID, TranslationService::limiterKey($user), md5('v1-reads'.'user:'.ERASED_ID), RadarWriteLimit::key(ERASED_ID), RadarSourceBudget::key(ERASED_ID), UserQueryAnswer::dailyKey(ERASED_ID)];

    foreach ($keys as $key) {
        Cache::put($key, 'x', 600);
    }

    foreach ($buckets as $bucket) {
        RateLimiter::hit($bucket, 600);
    }

    Cache::lock('radar:deliver:'.ERASED_ID, 60)->get();
    config(['sources.native_stubs' => false]);
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $this->getJson('/api/v1/me');
    $this->postJson('/api/v1/settings/card-sample');
    $routeBuckets = [md5('v1-me'.'user:'.ERASED_ID), md5('v1-card-sample'.'user:'.ERASED_ID.'|short'), md5('v1-card-sample'.'user:'.ERASED_ID.'|daily')];

    foreach ($routeBuckets as $routeBucket) {
        expect(RateLimiter::attempts($routeBucket))->toBeGreaterThan(0);
    }

    app(ErasureService::class)->erase($user, 'bot');

    foreach ($routeBuckets as $routeBucket) {
        expect(RateLimiter::attempts($routeBucket))->toBe(0);
    }

    expect(array_filter($keys, fn (string $key): bool => Cache::has($key)))->toBe([])
        ->and(array_filter($buckets, fn (string $bucket): bool => RateLimiter::attempts($bucket) > 0))->toBe([])
        ->and(Cache::lock('radar:deliver:'.ERASED_ID, 60)->get())->toBeTrue();
});

/** A numeric `throttle:60,1` (Livewire's upload route of the dashboards) is no named limiter and keys no API user. */
it('names every per-user route limiter, and every named route limiter is per user or per address', function (): void {
    $names = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'throttle:') && preg_match('/^throttle:\d/', $middleware) !== 1) {
                $names[] = substr($middleware, 9);
            }
        }
    }

    $byAddress = ['v1-auth', 'v1-no-access', 'v1-public', 'call-page', 'telegram-webhook', 'intake'];

    $perUser = [...ErasureService::USER_LIMITERS, ...array_keys(ErasureService::SUFFIXED_USER_LIMITERS), ErasureService::PER_ROUTE_LIMITER];

    expect(array_values(array_diff(array_unique($names), [...$perUser, ...$byAddress])))->toBe([])
        ->and(ErasureService::perRouteLimiterRoutes())->not->toBe([]);
});

it('logs the hash prefix of the subject, never the user id or the Telegram id', function (): void {
    Queue::fake();
    $lines = new ArrayObject;
    Log::listen(fn (MessageLogged $entry) => $lines->append($entry->message.' '.json_encode($entry->context)));
    ['user' => $user] = erasureSubject();

    $receipt = app(ErasureService::class)->erase($user, 'bot');

    $text = implode("\n", $lines->getArrayCopy());
    expect($text)->toContain($receipt->subjectPrefix())
        ->not->toContain((string) ERASED_ID)
        ->not->toContain((string) ERASED_TELEGRAM_ID)
        ->not->toContain($user->analytics_distinct_id);
});

it('refuses to erase outside local and testing while ERASURE_SUBJECT_KEY is blank or short, and changes nothing', function (string $key): void {
    Queue::fake();
    config(['erasure.subject_key' => $key]);
    app()->detectEnvironment(fn (): string => 'production');
    ['user' => $user] = erasureSubject();

    expect(fn () => app(ErasureService::class)->erase($user, 'bot'))->toThrow(ErasureKeyMissing::class);
    expect(User::query()->find(ERASED_ID))->not->toBeNull()
        ->and(ErasureRequest::query()->count())->toBe(0);
})->with(['blank' => '', 'short' => str_repeat('k', 31)]);

it('erases in testing with no key of its own through the stand-in key', function (): void {
    Queue::fake();
    config(['erasure.subject_key' => '']);
    ['user' => $user] = erasureSubject();

    $receipt = app(ErasureService::class)->erase($user, 'bot');

    expect($receipt->subjectHash)->toBe(SubjectKey::hash($user))->toMatch('/^[0-9a-f]{64}$/');
});

it('leaves only the second pass job holding the user id when the queue is the database', function (): void {
    config(['queue.default' => 'database']);
    ['user' => $user] = erasureSubject();

    app(ErasureService::class)->erase($user, 'bot');

    expect(DatabaseScan::find(erasedNeedles($user)))->toBe(['jobs.payload = '.ERASED_ID]);
});
