<?php

use App\Events\Requests\RequestAnswered;
use App\Models\ContactRequest;
use App\Models\ErasureRequest;
use App\Models\OwnerSeekerBlock;
use App\Models\RequestBlock;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Services\Privacy\ErasureLedger;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InitDataSigner;
use Tests\Support\RequestFixtures;

/*
 * DEC-125 (WP-85): an erasure of a seeker keeps what blocks his requests. The ledger row keeps the operator's block of
 * his requests and how many owners marked him a realtor or late within the warning's window, with no owner; the same
 * Telegram user signing in again gets the request block back, and the carried marks count in the several-owners
 * warning. The copy outside the database carries both, so a restore does not lose them.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('tmp');
    config(['erasure.subject_key' => 'carry-test-key-0123456789abcdef0123456789', 'erasure.ledger_disk' => 'erasure-ledger']);
    $this->owner = User::factory()->create();
    $this->listing = RequestFixtures::listing(['number' => 10000001], $this->owner);
});

function carrySignIn(): TestResponse
{
    return test()->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())]);
}

function carryReturning(): User
{
    return User::query()->where('telegram_user_id', InitDataSigner::TELEGRAM_USER_ID)->sole();
}

/** Marks the seeker by new owners, `$daysAgo` days back each. */
function carryMark(User $seeker, int ...$daysAgo): void
{
    foreach ($daysAgo as $days) {
        OwnerSeekerBlock::factory()->create(['owner_id' => User::factory()->create()->id, 'seeker_id' => $seeker->id, 'created_at' => now()->subDays($days)]);
    }
}

/** @return ArrayObject<int, string> the several-owners warnings logged from now on, as their context in JSON (no request id) */
function carryWarnings(): ArrayObject
{
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $message) use ($logged): void {
        if (str_contains($message->message, 'several owners')) {
            $logged[] = json_encode(array_intersect_key($message->context, array_flip(['user_id', 'owners', 'carried'])), JSON_THROW_ON_ERROR);
        }
    });

    return $logged;
}

it('gives a returning seeker the request block an operator set before his erasure, without its reason, until requests:unblock', function (): void {
    $seeker = RequestFixtures::seeker();
    $this->artisan('requests:block', ['user' => (string) $seeker->id, '--by' => 'ops', '--reason' => 'harvests numbers'])->assertSuccessful();

    app(ErasureService::class)->erase($seeker, 'bot');

    expect(ErasureRequest::query()->sole()->requests_blocked_at)->not->toBeNull()
        ->and(RequestBlock::query()->count())->toBe(0);
    carrySignIn()->assertOk();
    $returning = carryReturning();
    $block = RequestBlock::query()->find($returning->id);
    expect($block?->reason)->toBe(UserResolver::CARRIED_REQUEST_BLOCK)
        ->and($block?->by)->toBe('erasure');

    Sanctum::actingAs($returning, ['app:read', 'app:write']);
    $this->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($returning))
        ->assertForbidden()->assertJsonPath('code', 'requests_blocked');

    $this->artisan('requests:unblock', ['user' => (string) $returning->id, '--by' => 'ops'])->assertSuccessful();
    expect(RequestBlock::query()->find($returning->id))->toBeNull();
});

it('carries nothing for a seeker who was neither blocked nor marked', function (): void {
    app(ErasureService::class)->erase(RequestFixtures::seeker(), 'bot');

    $row = ErasureRequest::query()->sole();
    expect($row->requests_blocked_at)->toBeNull()
        ->and($row->seeker_marks)->toBeNull();
    carrySignIn()->assertOk();
    expect(RequestBlock::query()->count())->toBe(0);
});

it('keeps the number of the owners who marked him within the warning window, with no owner, and adds it to the next account\'s while it counts', function (): void {
    $seeker = RequestFixtures::seeker();
    carryMark($seeker, 40, 2);
    $owners = OwnerSeekerBlock::query()->pluck('owner_id')->all();

    app(ErasureService::class)->erase($seeker, 'bot');

    $row = ErasureRequest::query()->sole();
    expect($row->seeker_marks)->toBe(1)
        ->and(json_encode($row->getAttributes()))->not->toContain('"'.$owners[0].'"')->not->toContain('"'.$owners[1].'"');

    carrySignIn()->assertOk();
    $this->travel(1)->days();
    carryMark(carryReturning(), 0);
    app(ErasureService::class)->erase(carryReturning(), 'bot');
    expect(ErasureRequest::query()->sole()->seeker_marks)->toBe(2);

    carrySignIn()->assertOk();
    $this->travel(31)->days();
    carryMark(carryReturning(), 0);
    app(ErasureService::class)->erase(carryReturning(), 'bot');
    expect(ErasureRequest::query()->sole()->seeker_marks)->toBe(1);
});

it('carries nothing for a user without a Telegram id, whose hash no first contact can meet', function (): void {
    $user = User::factory()->create(['telegram_user_id' => null]);
    carryMark($user, 1);
    RequestBlock::query()->insert(['user_id' => $user->id, 'reason' => 'x', 'by' => 'ops', 'system_user' => 'app', 'created_at' => now()]);

    app(ErasureService::class)->erase($user, 'operator');

    $row = ErasureRequest::query()->sole();
    expect($row->requests_blocked_at)->toBeNull()
        ->and($row->seeker_marks)->toBeNull();
});

it('counts the carried marks in the several-owners warning and names the returning seeker', function (array $daysAgo, int $owners): void {
    $seeker = RequestFixtures::seeker();
    carryMark($seeker, ...$daysAgo);
    app(ErasureService::class)->erase($seeker, 'bot');
    carrySignIn()->assertOk();
    $returning = carryReturning();
    $logged = carryWarnings();
    $first = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => $returning->id]);
    $other = User::factory()->create();
    $second = ContactRequest::factory()->on(RequestFixtures::listing(['number' => 10000002], $other))->create(['seeker_id' => $returning->id]);

    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
    $this->postJson("/api/v1/owner/requests/{$first->id}/answer", ['action' => 'reason_agent'])->assertOk();
    Sanctum::actingAs($other, ['app:read', 'app:write']);
    $this->postJson("/api/v1/owner/requests/{$second->id}/answer", ['action' => 'reason_agent'])->assertOk();

    expect($logged->getArrayCopy())->toBe([json_encode(['user_id' => $returning->id, 'owners' => $owners, 'carried' => count($daysAgo)], JSON_THROW_ON_ERROR)]);
})->with([
    'two carried reach three with the first new mark' => [[3, 1], 3],
    'three carried: warned at the first new mark only' => [[5, 3, 1], 4],
]);

it('stops counting the carried number once the window after the erasure has passed, and the purge clears it then', function (): void {
    $seeker = RequestFixtures::seeker();
    carryMark($seeker, 1, 1);
    app(ErasureService::class)->erase($seeker, 'bot');
    carrySignIn()->assertOk();
    $this->travel(31)->days();
    $logged = carryWarnings();
    $request = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => carryReturning()->id]);

    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
    $this->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => 'reason_agent'])->assertOk();
    $this->artisan('privacy:purge-operational')->assertSuccessful();

    expect($logged->getArrayCopy())->toBe([])
        ->and(ErasureRequest::query()->sole()->seeker_marks)->toBeNull();
});

it('keeps the owner\'s answer and its event when the warning cannot be checked', function (): void {
    Event::fake([RequestAnswered::class]);
    $request = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => RequestFixtures::seeker()->id]);
    Schema::drop('erasure_requests');

    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
    $this->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => 'reason_agent'])->assertOk();

    Event::assertDispatched(RequestAnswered::class);
});

it('writes the request block and the number of marks into the copy outside the database, and puts them back on a replay after a restore', function (): void {
    $seeker = RequestFixtures::seeker();
    carryMark($seeker, 1);
    $this->artisan('requests:block', ['user' => (string) $seeker->id, '--by' => 'ops', '--reason' => 'harvests numbers'])->assertSuccessful();
    $erasedAt = now()->subSecond()->toIso8601String();

    app(ErasureService::class)->erase($seeker, 'bot');

    $disk = Storage::disk('erasure-ledger');
    $object = json_decode((string) $disk->get($disk->allFiles()[0]), true);
    expect($object['requests_blocked'])->toBeTrue()
        ->and($object['marks'])->toBe(1);

    ErasureRequest::query()->delete();
    $this->artisan('privacy:replay-erasures', ['--since' => $erasedAt])->expectsOutputToContain('1 ledger rows put back')->assertSuccessful();

    $row = ErasureRequest::query()->sole();
    expect($row->requests_blocked_at)->not->toBeNull()
        ->and($row->seeker_marks)->toBe(1);
});

it('reads a user copy written before DEC-125 as not knowing the two fields, writes an owner listing\'s without them, and refuses a user copy changed or stripped', function (string $change): void {
    $at = now()->utc()->format('Y-m-d\TH:i:s.u\Z');
    $hash = str_repeat('a', 64);
    $old = ['kind' => 'user', 'hash' => $hash, 'mode' => 'delete', 'blocked' => false, 'at' => $at, 'key_id' => (string) SubjectKey::keyId()];
    $old['mac'] = SubjectKey::sign([$old['kind'], $old['hash'], $old['mode'], 'false', $old['at'], $old['key_id']]);
    $disk = Storage::disk('erasure-ledger');
    $disk->put(config('erasure.ledger_path').'/'.now()->format('Y-m-d').'/old.json', json_encode($old, JSON_THROW_ON_ERROR));
    $ledger = app(ErasureLedger::class);
    $ledger->record(ErasureLedger::KIND_USER, str_repeat('b', 64), ErasureLedger::MODE_DELETE, false, null, true, 2);
    $ledger->record(ErasureLedger::KIND_OWNER_LISTING, str_repeat('c', 64), ErasureLedger::MODE_PURGE);
    $read = $ledger->since(now()->subMinute());

    expect(collect($read['entries'])->firstWhere('hash', $hash))->toMatchArray(['requests_blocked' => null, 'marks' => null])
        ->and(collect($read['entries'])->firstWhere('hash', str_repeat('b', 64)))->toMatchArray(['requests_blocked' => true, 'marks' => 2])
        ->and(collect($read['entries'])->firstWhere('hash', str_repeat('c', 64)))->toMatchArray(['requests_blocked' => null, 'marks' => null]);
    $listing = collect($disk->allFiles())->first(fn (string $file): bool => str_contains($file, 'owner_listing'));
    expect(array_keys(json_decode((string) $disk->get($listing), true)))->toBe(['kind', 'hash', 'mode', 'blocked', 'at', 'key_id', 'mac']);

    $new = collect($disk->allFiles())->first(fn (string $file): bool => str_contains($file, '-user-'));
    $forged = json_decode((string) $disk->get($new), true);
    match ($change) {
        'marks' => $forged['marks'] = 0,
        'requests_blocked' => $forged['requests_blocked'] = false,
        'stripped' => $forged = array_diff_key($forged, ['requests_blocked' => true, 'marks' => true]),
    };
    $disk->put($new, json_encode($forged, JSON_THROW_ON_ERROR));

    expect($ledger->since(now()->subMinute())['unsigned'])->toBe([$new]);
})->with(['marks', 'requests_blocked', 'stripped']);
