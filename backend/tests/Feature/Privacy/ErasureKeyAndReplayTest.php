<?php

use App\Models\ErasedSeekerLimit;
use App\Models\ErasureRequest;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Identity\UserResolver;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DatabaseScan;
use Tests\Support\ErasureFixtures;
use Tests\Support\InitDataSigner;

/*
 * WP-47, review fix round 1: the subject key fails closed (S-M2, S-I2) — outside local and testing no new Telegram user
 * is created without a usable `ERASURE_SUBJECT_KEY` (`503 source_unavailable`), every ledger row and object names the
 * key's id, and a change of key is reported — and the replay fails closed on its input (S-M3, S-L1): unreadable, unsigned, forged or
 * other-key objects are counted and named and the command exits non-zero, and `--since` takes only ISO 8601 with an
 * explicit offset.
 */

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    Storage::fake('tmp');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
});

/** @return Closure(): list<array{0: string, 1: string, 2: array<string, mixed>}> */
function keyLines(): Closure
{
    $lines = new ArrayObject;
    Log::listen(function (MessageLogged $entry) use ($lines): void {
        $lines->append([$entry->level, $entry->message, $entry->context]);
    });

    return fn (): array => array_values($lines->getArrayCopy());
}

/** Erases a user after a "dump" and restores the dump; answers the dump's time with its offset. */
function erasedAfterDump(int $telegramId): string
{
    Date::setTestNow('2026-11-29 03:00:00');
    $user = User::factory()->telegram()->create(['telegram_user_id' => $telegramId]);
    $dump = DatabaseScan::copy();
    Date::setTestNow('2026-11-29 04:00:00');
    app(ErasureService::class)->erase($user, 'bot');
    DatabaseScan::restore($dump);

    return '2026-11-29T03:00:00Z';
}

it('refuses to create a Telegram user outside local and testing while ERASURE_SUBJECT_KEY is unusable, logging the key once', function (string $key): void {
    SubjectKey::forgetRefusalLog();
    config(['erasure.subject_key' => $key]);
    app()->detectEnvironment(fn (): string => 'staging');
    $lines = keyLines();

    $this->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())])
        ->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
    $this->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())])->assertStatus(503);

    $critical = array_values(array_filter($lines(), fn (array $line): bool => $line[0] === 'critical'));
    expect(User::query()->count())->toBe(0)
        ->and(array_column($critical, 1))->toBe(['ERASURE_SUBJECT_KEY is blank or shorter than 32 bytes: no new Telegram user is created until it is set.'])
        ->and(json_encode($critical))->not->toContain(ErasureFixtures::KEY);

    $this->travel(61)->minutes();
    $this->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())])->assertStatus(503);
    expect(array_filter($lines(), fn (array $line): bool => $line[0] === 'critical'))->toHaveCount(2);
})->with(['blank' => '', 'short' => str_repeat('k', 31)]);

it('boots outside local and testing without ERASURE_SUBJECT_KEY: no boot check exists', function (): void {
    expect(method_exists(AppServiceProvider::class, 'refuseUnusableErasureKey'))->toBeFalse();
});

it('lets an existing Telegram user sign in while the key is unusable outside local and testing', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID]);
    config(['erasure.subject_key' => '']);
    app()->detectEnvironment(fn (): string => 'staging');

    $this->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())])->assertOk();
    expect(User::query()->sole()->id)->toBe($user->id);
});

it('names the key id on the ledger row and in the ledger object', function (): void {
    $user = User::factory()->telegram()->create();

    app(ErasureService::class)->erase($user, 'bot');

    $disk = Storage::disk('erasure-ledger');
    $object = json_decode((string) $disk->get($disk->allFiles()[0]), true);
    expect(SubjectKey::keyId())->toBe(substr(hash_hmac('sha256', 'homi-erasure-key-id', ErasureFixtures::KEY), 0, 16))
        ->and(ErasureRequest::query()->sole()->key_id)->toBe(SubjectKey::keyId())
        ->and($object['key_id'])->toBe(SubjectKey::keyId())
        ->and($object['mac'])->toMatch('/^[0-9a-f]{64}$/');
});

it('logs a critical line on a first contact while ledger rows of another key id exist', function (): void {
    UserResolver::forgetForeignKeyLog();
    ErasureRequest::factory()->blocked()->create(['key_id' => str_repeat('0', 16)]);
    $lines = keyLines();

    $this->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())])->assertOk();

    $critical = array_values(array_filter($lines(), fn (array $line): bool => $line[0] === 'critical'));
    expect(array_map(fn (array $line): array => [$line[1], array_keys($line[2])], $critical))->toBe([
        ['The erasure ledger holds rows of another ERASURE_SUBJECT_KEY: the block that survives an erasure (DEC-116) cannot find their subjects.', ['request_id']],
    ]);
});

it('logs a critical line on a first contact while limits kept under another key still count', function (int $minutes, array $lines): void {
    UserResolver::forgetForeignKeyLog();
    ErasedSeekerLimit::factory()->create(['key_id' => str_repeat('0', 16), 'expires_at' => now()->addMinutes($minutes)]);
    ErasedSeekerLimit::factory()->create();
    $logged = keyLines();

    app(UserResolver::class)->createForTelegramId(5550001001);

    expect(array_column(array_filter($logged(), fn (array $line): bool => $line[0] === 'critical'), 1))->toBe($lines);
})->with([
    'counting' => [1, ['Limits kept over an erasure were made with another ERASURE_SUBJECT_KEY: they no longer hold for their seekers.']],
    'past its end' => [-1, []],
]);

it('logs the rows of another key id at most once an hour per process, however many users arrive', function (): void {
    UserResolver::forgetForeignKeyLog();
    ErasureRequest::factory()->blocked()->create(['key_id' => str_repeat('0', 16)]);
    $lines = keyLines();
    $resolver = app(UserResolver::class);
    $critical = fn (): int => count(array_filter($lines(), fn (array $line): bool => $line[0] === 'critical'));

    $resolver->createForTelegramId(5550001001);
    $resolver->createForTelegramId(5550001002);
    expect($critical())->toBe(1);

    $this->travel(61)->minutes();
    $resolver->createForTelegramId(5550001003);
    expect($critical())->toBe(2)
        ->and(User::query()->count())->toBe(3);
});

it('warns once when the stand-in key of local and testing is used', function (): void {
    SubjectKey::forgetStandInWarning();
    config(['erasure.subject_key' => 'short']);
    $lines = keyLines();
    $user = User::factory()->telegram()->create(['telegram_user_id' => 42]);

    SubjectKey::hash($user);
    SubjectKey::hash($user);

    expect(array_values(array_filter($lines(), fn (array $line): bool => $line[0] === 'warning')))->toBe([
        ['warning', 'ERASURE_SUBJECT_KEY is blank or short: the fixed stand-in key of local and testing hashes the erasure subjects.', []],
    ]);
});

it('marks the Telegram id of a first contact as a sensitive parameter', function (): void {
    $parameter = (new ReflectionMethod(SubjectKey::class, 'tryHashTelegramId'))->getParameters()[0];

    expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1);
});

it('refuses ledger objects of another key id and exits non-zero', function (): void {
    $since = erasedAfterDump(900000010);
    config(['erasure.subject_key' => 'rotated-key-0123456789abcdef0123456789abc']);

    $this->artisan('privacy:replay-erasures', ['--since' => $since])
        ->expectsOutputToContain('of another ERASURE_SUBJECT_KEY')
        ->assertFailed();
});

it('counts and names a ledger object that does not read, and exits non-zero', function (): void {
    $since = erasedAfterDump(900000011);
    $disk = Storage::disk('erasure-ledger');
    $file = $disk->allFiles()[0];
    $disk->put($file, substr((string) $disk->get($file), 0, 20));

    $this->artisan('privacy:replay-erasures', ['--since' => $since])
        ->expectsOutputToContain("Unreadable ledger object: {$file}")
        ->assertFailed();
});

it('refuses an unsigned or forged ledger object: it erases nobody and clears no block', function (array $object): void {
    $returning = User::factory()->telegram()->create(['telegram_user_id' => 777000111]);
    $hash = SubjectKey::hash($returning);
    ErasureRequest::factory()->blocked()->create(['subject_hash' => $hash]);
    Storage::disk('erasure-ledger')->put('erasure-ledger/2099-01-01/x.json', json_encode(['kind' => 'user', 'hash' => $hash, 'mode' => 'delete', 'blocked' => false, 'at' => '2099-01-01T00:00:00.000000Z', ...$object]));

    $this->artisan('privacy:replay-erasures', ['--since' => now()->subDay()->toIso8601String()])
        ->expectsOutputToContain('Unsigned or forged ledger object: erasure-ledger/2099-01-01/x.json')
        ->assertFailed();

    expect(User::query()->find($returning->id))->not->toBeNull()
        ->and(ErasureRequest::query()->where('subject_hash', $hash)->value('blocked_at'))->not->toBeNull();
})->with([
    'unsigned' => [['key_id' => substr(hash_hmac('sha256', 'homi-erasure-key-id', ErasureFixtures::KEY), 0, 16)]],
    'forged' => [['key_id' => substr(hash_hmac('sha256', 'homi-erasure-key-id', ErasureFixtures::KEY), 0, 16), 'mac' => str_repeat('a', 64)]],
]);

it('takes --since only as ISO 8601 with an explicit offset', function (string $since): void {
    $this->artisan('privacy:replay-erasures', ['--since' => $since])->expectsOutputToContain('--since')->assertFailed();
})->with(['a word' => 'tomorrow', 'no offset' => '2026-11-29 08:00', 'no offset, ISO' => '2026-11-29T08:00:00', 'a date' => '2026-11-29']);

it('replays from a --since with Z or a numeric offset', function (string $since): void {
    Date::setTestNow('2026-11-29 03:00:00');
    $user = User::factory()->telegram()->create(['telegram_user_id' => 900000012]);
    $dump = DatabaseScan::copy();
    Date::setTestNow('2026-11-29 04:00:00');
    app(ErasureService::class)->erase($user, 'bot');
    DatabaseScan::restore($dump);

    $this->artisan('privacy:replay-erasures', ['--since' => $since])->expectsOutputToContain('1 users erased again')->assertSuccessful();

    expect(User::query()->find($user->id))->toBeNull();
})->with(['Z' => '2026-11-29T03:00:00Z', 'Tashkent' => '2026-11-29T08:00:00+05:00', 'fraction' => '2026-11-29T03:00:00.000000+00:00']);
