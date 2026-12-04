<?php

use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\OwnerPhone;
use App\Services\Owner\PhoneWindow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakePlaceLookup;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84, "Leak protections" (DEC-72, SEC-REQ-052): a write of the cabinet that PostgreSQL refuses (a temporary CHECK
 * constraint) reaches neither the log, nor `failed_jobs`, nor the rendered answer with its values: the request answers
 * `503 source_unavailable`, the queued job records `PersonalDataWriteFailed` with the SQL's placeholders only. Part B
 * repeats it on the phone write.
 */

const WRITE_SENTINEL = 'HOMI-SENTINEL-7731';

const WRITE_PHONE = '+998937264815';

const WRITE_PHONE_TG = 700500600;

/** The confirmation of the owner's number as WP-88's contact branch will make it, queued: no number in its payload. */
final class PhoneWriteProbeJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(PhoneWindow $window): void
    {
        $window->accept(WRITE_PHONE_TG, WRITE_PHONE_TG, OwnerPhone::fromContact(WRITE_PHONE) ?? throw new LogicException('Not a number.'));
    }
}

/** Whether a digit run of the number shows in the text, with separators between digits removed. */
function phoneWriteLeaks(string $text): bool
{
    $joined = (string) preg_replace('/(?<=\d)[\s\-().]+(?=\d)/', '', $text);

    return array_any(['998937264815', '937264815', '7264815'], fn (string $run): bool => str_contains($text, $run) || str_contains($joined, $run));
}

/** An owner with a filled draft whose phone window is open. */
function phoneWriteDraft(): OwnerListing
{
    return OwnerListing::factory()->for(User::factory()->create(['telegram_user_id' => WRITE_PHONE_TG]))->filled()
        ->create(['phone_window_until' => now()->addMinutes(10)]);
}

beforeEach(function (): void {
    $this->app->instance(PlaceLookup::class, FakePlaceLookup::fromFixture());
    Storage::fake('local');
    Storage::fake('public');
    config(['media.disks.private' => 'local', 'media.disks.public' => 'public', 'queue.failed.driver' => 'database-uuids']);
    $this->logged = new ArrayObject;
    Log::listen(function (MessageLogged $entry): void {
        $context = array_map(fn (mixed $value): mixed => $value instanceof Throwable ? (string) $value : $value, $entry->context);
        $this->logged->append($entry->message.' '.json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    });
});

/** Runs the closure with a CHECK constraint on `owner_listings`, dropped afterwards whatever happens. */
function withOwnerCheck(string $check, Closure $run): void
{
    DB::statement("alter table owner_listings add constraint wp84_leak_probe check ({$check})");

    try {
        $run();
    } finally {
        DB::statement('alter table owner_listings drop constraint if exists wp84_leak_probe');
    }
}

it('answers 503 and logs no value of a refused write inside a request', function (): void {
    $user = User::factory()->create();
    $draft = OwnerListing::factory()->for($user)->filled()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);

    withOwnerCheck("landmark is null or landmark not like 'HOMI-SENTINEL%'", function () use ($draft): void {
        $response = $this->patchJson("/api/v1/owner/listings/{$draft->id}", ['landmark' => WRITE_SENTINEL, 'lat' => 41.28777, 'lon' => 69.20111]);

        $response->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
        expect($response->getContent())->not->toContain(WRITE_SENTINEL)->not->toContain('41.28777');
    });

    $log = implode("\n", $this->logged->getArrayCopy());

    expect($log)->toContain('PersonalDataWriteFailed')->toContain('23514')
        ->not->toContain(WRITE_SENTINEL)->not->toContain('41.28777')->not->toContain('69.20111');
});

it('records the mapped exception of a refused write inside a queued job, without its values', function (): void {
    $listing = OwnerListing::factory()->for(User::factory())->filled()->active()->create();
    Storage::disk('local')->put('originals/probe.jpg', OwnerPhotoBytes::jpeg());
    OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => 1, 'original_path' => 'originals/probe.jpg']);

    config(['queue.default' => 'database']);

    withOwnerCheck('photo_token is null', function () use ($listing): void {
        WritePublicPhotos::dispatch($listing->id);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => (string) config('media.queue', 'media'), '--stop-when-empty' => true, '--backoff' => 0, '--sleep' => 0, '--memory' => 2048])->assertExitCode(0);
    });

    $token = basename((string) (Storage::disk('public')->directories('owner')[0] ?? ''));
    $failed = (string) DB::table('failed_jobs')->value('exception');
    $log = implode("\n", $this->logged->getArrayCopy());

    expect($token)->toMatch('/^\d{20}$/')
        ->and($failed)->toContain('PersonalDataWriteFailed')->not->toContain($token)->not->toContain(substr($token, 0, 10))->not->toContain('23514: ')
        ->and($log)->not->toContain($token)
        ->and($listing->fresh()?->photo_token)->toBeNull();
});

it('answers 503 and logs no digit of the number when the phone write is refused inside a request', function (): void {
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    $draft = phoneWriteDraft();
    Route::post('api/v1/_probe/phone-write', function (): void {
        app(PhoneWindow::class)->accept(WRITE_PHONE_TG, WRITE_PHONE_TG, OwnerPhone::fromContact(WRITE_PHONE) ?? throw new LogicException('Not a number.'));
    });

    withOwnerCheck('phone is null', function (): void {
        $response = $this->postJson('/api/v1/_probe/phone-write');

        $response->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
        expect(phoneWriteLeaks((string) $response->getContent()))->toBeFalse();
    });

    $log = implode("\n", $this->logged->getArrayCopy());

    expect($log)->toContain('PersonalDataWriteFailed')->toContain('23514')
        ->and(phoneWriteLeaks($log))->toBeFalse()
        ->and($draft->fresh()?->phone)->toBeNull();
});

it('records the mapped exception of a refused phone write inside a queued job, without a digit of the number', function (): void {
    config(['contacts.author_key_secret' => str_repeat('k', 32), 'queue.default' => 'database']);
    $draft = phoneWriteDraft();

    withOwnerCheck('phone is null', function (): void {
        PhoneWriteProbeJob::dispatch();
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--backoff' => 0, '--sleep' => 0, '--memory' => 2048])->assertExitCode(0);
    });

    $failed = DB::table('failed_jobs')->sole(['payload', 'exception']);
    $log = implode("\n", $this->logged->getArrayCopy());

    expect((string) $failed->exception)->toContain('PersonalDataWriteFailed')->toContain('phone')
        ->and(phoneWriteLeaks((string) $failed->exception))->toBeFalse()
        ->and(phoneWriteLeaks((string) $failed->payload))->toBeFalse()
        ->and(phoneWriteLeaks($log))->toBeFalse()
        ->and($draft->fresh()?->phone)->toBeNull();
});
