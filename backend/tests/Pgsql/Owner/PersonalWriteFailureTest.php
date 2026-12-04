<?php

use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Owner\Contracts\PlaceLookup;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
