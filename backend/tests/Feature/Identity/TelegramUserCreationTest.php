<?php

use App\Enums\Access\AccessGrantState;
use App\Events\Listings\ContactQuotaExceeded;
use App\Models\AccessGrant;
use App\Models\ErasureRequest;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Services\Listings\ContactDisclosure;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ActionLogPartitions;
use Tests\Support\DatabaseScan;
use Tests\Support\ErasureFixtures;
use Tests\Support\FailingCacheStore;
use Tests\Support\InitDataSigner;

/*
 * WP-47, review fix round 1 (S-L11, DEC-117, P-L6): one creator of Telegram users, `UserResolver::createForTelegramId()`,
 * with the erasure ledger's checks — a subject blocked at its erasure comes back blocked (DEC-116), and a subject that
 * erased its data earlier in the same Asia/Tashkent day comes back with that day's limits used up (DEC-117) — and a
 * returning user starts with nothing of the old one.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-29 09:00:00');
    ActionLogPartitions::cover(now());
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    Storage::fake('tmp');
    config([
        'erasure.subject_key' => ErasureFixtures::KEY,
        'erasure.ledger_disk' => 'erasure-ledger',
        'contacts.soft_limit' => 3,
        'contacts.hard_limit' => 5,
        'rate_limits.listing_opens_per_day' => 2,
        'votes.thresholds.rented' => 2.0,
        'votes.min_voters.rented' => 2,
    ]);
});

function creationSignIn(): User
{
    test()->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())])->assertOk();

    return User::query()->where('telegram_user_id', InitDataSigner::TELEGRAM_USER_ID)->sole();
}

it('creates a Telegram user through one public method that applies the block that survives an erasure', function (): void {
    ErasureRequest::factory()->blocked()->create(['subject_hash' => SubjectKey::tryHashTelegramId(5550007777)]);

    $user = app(UserResolver::class)->createForTelegramId(5550007777, ['language_code' => 'ru']);

    expect($user->wasRecentlyCreated)->toBeTrue()
        ->and($user->telegram_user_id)->toBe(5550007777)
        ->and(AccessGrant::query()->find($user->id)?->state)->toBe(AccessGrantState::Blocked);
});

it('lets no code under app/ but UserResolver write telegram_user_id', function (): void {
    $offenders = [];

    foreach (File::allFiles(app_path()) as $file) {
        if ($file->getExtension() !== 'php' || $file->getRealPath() === realpath(app_path('Services/Identity/UserResolver.php'))) {
            continue;
        }

        foreach (explode("\n", $file->getContents()) as $number => $line) {
            $writesKey = preg_match('/[\'"]telegram_user_id[\'"]\s*=>/', $line) === 1 && preg_match('/[\'"]telegram_user_id[\'"]\s*=>\s*[\'"]integer[\'"]/', $line) !== 1;
            $assigns = preg_match('/->telegram_user_id\s*(=[^=>]|\?\?=)/', $line) === 1;

            if ($writesKey || $assigns) {
                $offenders[] = $file->getRelativePathname().':'.($number + 1);
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('counts the day\'s card opens and contact limits as used up for a subject that erased its data earlier that Tashkent day', function (): void {
    $old = creationSignIn();
    app(ErasureService::class)->erase($old, 'bot');

    $this->travel(2)->hours();
    $new = creationSignIn();
    Sanctum::actingAs($new, ['app:read', 'app:write']);

    expect($new->id)->not->toBe($old->id);
    $this->getJson('/api/v1/listings/100001')->assertTooManyRequests()->assertJsonPath('reason', 'daily')
        ->assertHeader('Retry-After', (string) (8 * 3600));
    expect(app(ContactDisclosure::class)->decide($new, 100001))->toBeFalse();
});

it('gives a subject that erased its data the day before its full daily limits', function (): void {
    $old = creationSignIn();
    app(ErasureService::class)->erase($old, 'bot');

    Date::setTestNow('2026-11-29 19:00:00');
    $new = creationSignIn();
    Sanctum::actingAs($new, ['app:read', 'app:write']);

    $this->getJson('/api/v1/listings/100001')->assertOk();
    expect(app(ContactDisclosure::class)->decide($new, 100001))->toBeTrue();
});

it('gives a returning user nothing of the old one: every table of the new id is empty but his fresh defaults', function (): void {
    ['user' => $user] = ErasureFixtures::fullUser();
    $user->forceFill(['telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID])->save();
    $oldDistinctId = $user->analytics_distinct_id;

    app(ErasureService::class)->erase($user, 'bot');
    $new = creationSignIn();

    $counts = collect(['favorites', 'listing_views', 'hidden_listings', 'blocked_authors', 'listing_votes', 'found_answers', 'radars', 'radar_deliveries', 'radar_outbox', 'user_action_log'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->where('user_id', $new->id)->count()])->filter()->all();

    expect(DatabaseScan::find([ErasureFixtures::USER_ID, $oldDistinctId]))->toBe([])
        ->and($counts)->toBe([])
        ->and($new->id)->not->toBe(ErasureFixtures::USER_ID)
        ->and($new->analytics_distinct_id)->not->toBe($oldDistinctId)
        ->and(DB::table('media_file_references')->where('owner_id', (string) $new->id)->count())->toBe(0);
});

it('never flags a returning user whose day is used up, however often he asks', function (): void {
    Event::fake([ContactQuotaExceeded::class]);
    $old = creationSignIn();
    app(ErasureService::class)->erase($old, 'bot');
    $new = creationSignIn();
    AccessGrant::query()->find($new->id) ?? AccessGrant::factory()->for($new)->create();
    Sanctum::actingAs($new, ['app:read', 'app:write']);

    foreach ([100001, 100002, 100003, 100004, 100005, 100006, 100007] as $number) {
        $this->postJson("/api/v1/listings/{$number}/contact")->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
    }

    Event::assertNotDispatched(ContactQuotaExceeded::class);
    expect(AccessGrant::query()->find($new->id)?->flagged_at)->toBeNull();
});

it('lets a returning user in when the cache fails while his day is seeded, and logs his internal id only', function (): void {
    $old = creationSignIn();
    app(ErasureService::class)->erase($old, 'bot');
    FailingCacheStore::install('contact:');
    $lines = new ArrayObject;
    Log::listen(fn (MessageLogged $entry) => $entry->level === 'warning' ? $lines->append([$entry->message, array_diff_key($entry->context, ['request_id' => true])]) : null);

    $new = creationSignIn();

    expect($lines->getArrayCopy())->toBe([
        ['The limits of the day could not be seeded for a user who erased his data today (DEC-117).', ['user_id' => $new->id, 'exception' => RuntimeException::class]],
    ]);
});
