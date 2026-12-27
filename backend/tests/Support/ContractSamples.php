<?php

namespace Tests\Support;

use App\Enums\ContactMode;
use App\Enums\Identity\BotChatState;
use App\Models\ContactRequest;
use App\Models\ListingView;
use App\Models\MediaFile;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\Radar;
use App\Models\Source;
use App\Models\SourceListing;
use App\Models\User;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\FlowOption;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;

/**
 * The sample requests of the WP-48 contract tests (`tests/Feature/Contract`): one successful call of every method of
 * `docs/api/openapi.json` — the flagged methods once per bound driver, the native methods against real code with
 * factories — and one error answer per error code. A class, not Pest functions: global helper names of the test files
 * collide, and several files share the samples.
 *
 * A sample's request is a closure the test calls after `prepare()` (and, for a flagged method, after
 * `useDriver()`), so it may create rows and change config; the dataset arrays themselves are built when Pest collects
 * the tests and touch nothing.
 */
final class ContractSamples
{
    /** The default search of the Mini App (WP-24). */
    public const string SEARCH = 'city=tashkent&deal=rent_long';

    private static ?OpenApiSchema $schema = null;

    /**
     * The setup every contract test starts from: no request leaves the test, legacy answers from its golden fixtures
     * through `LegacyListingsHttp`, the clock is fixed, and a Telegram user is signed in with every ability.
     */
    public static function prepare(): User
    {
        Http::preventStrayRequests();
        Sleep::fake();
        Date::setTestNow('2026-11-27 09:00:00');
        ActionLogPartitions::cover(now());
        config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
        LegacyListingsHttp::fake();

        $user = User::factory()->telegram()->create();
        Sanctum::actingAs($user, ['app:read', 'app:write', 'media:write']);

        return $user;
    }

    /**
     * Puts features on one driver for everyone.
     *
     * @param  list<string>  $features
     */
    public static function useDriver(array $features, string $driver): void
    {
        foreach ($features as $feature) {
            Feature::globally()->activate($feature, ['everyone' => $driver]);
        }

        Feature::flushCache();
    }

    public static function schema(): OpenApiSchema
    {
        return self::$schema ??= OpenApiSchema::load();
    }

    /**
     * Where an answer breaks the contract of its operation; empty when it fits.
     *
     * @return list<string>
     */
    public static function contractErrors(string $operation, TestResponse $response): array
    {
        return self::schema()->errors($operation, $response->status(), (string) $response->getContent());
    }

    /**
     * The flagged methods: `[features, operation, request, status, sources, statuses?]`, the method's own feature
     * first. The request runs once per bound driver with every listed feature on that driver. `sources` overrides
     * `meta.source` on success and `statuses` overrides the status for a driver.
     *
     * @return array<string, array{0: list<string>, 1: string, 2: Closure(string): TestResponse, 3: int, 4: array<string, string>, 5?: array<string, int>}>
     */
    public static function flagged(): array
    {
        $listings = ['source.listings.feed', 'source.listings.count', 'source.listings.new', 'source.listings.flow', 'source.listings.map', 'source.listings.card'];
        $get = fn (string $uri, string $locale = 'ru'): Closure => fn (string $driver): TestResponse => test()->getJson($uri, ['Accept-Language' => $locale]);
        $search = fn (string $uri): Closure => function (string $driver) use ($uri, $get): TestResponse {
            if ($driver === 'native') {
                NativeListings::publish();
            }

            return $get($uri)($driver);
        };
        $landing = static fn (string $uri): Closure => static function (string $driver) use ($uri): TestResponse {
            config(['brand.bot_username' => 'homi_fixture_bot']);
            if ($driver === 'legacy') {
                config(['legacy.fake' => true, 'legacy.landing.base_url' => 'https://legacy-landing.test']);
            } elseif ($driver === 'native') {
                config(['owner.public' => true]);
                NativeListings::publish();
            }

            return test()->getJson($uri);
        };
        $post = fn (string $uri, string $locale = 'ru', array $body = []): Closure => fn (string $driver): TestResponse => test()->postJson($uri, $body, ['Accept-Language' => $locale]);

        return [
            'GET /reference' => [['source.reference'], 'GET /reference', $get('/api/v1/reference'), 200, []],
            'GET /cities' => [['source.cities'], 'GET /cities', $get('/api/v1/cities'), 200, []],
            'GET /listings' => [$listings, 'GET /listings', $search('/api/v1/listings?'.self::SEARCH), 200, []],
            'GET /listings, mixed with owner listings' => [$listings, 'GET /listings', function (string $driver): TestResponse {
                NativeListings::publish();

                return test()->getJson('/api/v1/listings?'.self::SEARCH);
            }, 200, []],
            'GET /listings/count' => [$listings, 'GET /listings/count', $search('/api/v1/listings/count?'.self::SEARCH), 200, []],
            'GET /listings/new' => [$listings, 'GET /listings/new', function (string $driver): TestResponse {
                if ($driver === 'native') {
                    NativeListings::publish();
                }

                return test()->getJson('/api/v1/listings/new?'.self::SEARCH.'&since='.now()->subDay()->getTimestamp());
            }, 200, []],
            'GET /listings/flow' => [$listings, 'GET /listings/flow', function (string $driver) use ($get, $search): TestResponse {
                return $driver === 'native'
                    ? $search('/api/v1/listings/flow?'.self::SEARCH)($driver)
                    : $get('/api/v1/listings/flow?'.self::SEARCH.'&rooms[]=1&price_max=300')($driver);
            }, 200, []],
            'GET /listings/map' => [$listings, 'GET /listings/map', $search('/api/v1/listings/map?'.self::SEARCH), 200, []],
            'GET /listings/{number}' => [$listings, 'GET /listings/{number}', function (string $driver) use ($get): TestResponse {
                $number = $driver === 'native' ? NativeListings::publish()->number : 100001;

                return $get("/api/v1/listings/{$number}")($driver);
            }, 200, []],
            'GET /listings/{number}, preview' => [$listings, 'GET /listings/{number}', function (string $driver) use ($get): TestResponse {
                $number = $driver === 'native' ? NativeListings::publish()->number : 100001;

                return $get("/api/v1/listings/{$number}?preview=1")($driver);
            }, 200, []],
            'GET /listings/{number}, an owner listing' => [$listings, 'GET /listings/{number}', function (string $driver): TestResponse {
                $number = $driver === 'stub' ? 10000001 : NativeListings::publish()->number;

                return test()->getJson("/api/v1/listings/{$number}");
            }, 200, ['legacy' => 'native']],
            'POST /listings/{number}/contact' => [['source.listings.contact', ...$listings], 'POST /listings/{number}/contact', function (string $driver) use ($post): TestResponse {
                $number = $driver === 'native' ? RequestFixtures::listing(['contact_mode' => ContactMode::Phone])->number : 100001;

                return $post("/api/v1/listings/{$number}/contact")($driver);
            }, 200, []],
            'POST /listings/{number}/translation' => [['source.listings.translation', ...$listings], 'POST /listings/{number}/translation', function (string $driver) use ($post): TestResponse {
                $number = $driver === 'native' ? NativeListings::publish()->number : 100001;

                return $post("/api/v1/listings/{$number}/translation", 'uz')($driver);
            }, 200, [], ['native' => 404]],
            'GET /landing/live' => [['source.landing.live'], 'GET /landing/live', $landing('/api/v1/landing/live'), 200, []],
            'GET /landing/pins' => [['source.landing.pins'], 'GET /landing/pins', $landing('/api/v1/landing/pins?deal=rent'), 200, []],
            'GET /landing/pins, sale' => [['source.landing.pins'], 'GET /landing/pins', $landing('/api/v1/landing/pins?deal=sale'), 200, []],
        ];
    }

    /**
     * The collectors' methods (WP-102): a source's token, not a user's, and no driver, so no `meta.source`.
     *
     * @return array<string, array{0: string, 1: Closure(User): TestResponse, 2: int}>
     */
    public static function intake(): array
    {
        return [
            'POST /intake/listings' => ['POST /intake/listings', fn (User $user): TestResponse => IntakeApi::pushIntake(Source::factory()->create(), [IntakeApi::intakeItem(), ['event' => 'created']]), 202],
            'GET /intake/listings/{externalId}' => ['GET /intake/listings/{externalId}', function (User $user): TestResponse {
                $source = Source::factory()->create();
                $listing = SourceListing::factory()->for($source)->create(['external_id' => 'post-42:0']);
                app('auth')->forgetGuards();

                return test()->withToken($source->createToken('collector', ['intake:write'])->plainTextToken)->getJson("/api/v1/intake/listings/{$listing->external_id}");
            }, 200],
        ];
    }

    /**
     * The native methods: `[operation, request, status]`, against real code (`SOURCES_NATIVE_STUBS` is off in tests)
     * with factories. The request gets the signed-in user of `prepare()`.
     *
     * @return array<string, array{0: string, 1: Closure(User): TestResponse, 2: int}>
     */
    public static function native(): array
    {
        return [
            'GET /me' => ['GET /me', fn (User $user): TestResponse => test()->getJson('/api/v1/me'), 200],
            'GET /settings' => ['GET /settings', fn (User $user): TestResponse => test()->getJson('/api/v1/settings'), 200],
            'PATCH /settings' => ['PATCH /settings', fn (User $user): TestResponse => test()->patchJson('/api/v1/settings', ['currency' => 'UZS']), 200],
            'POST /settings/card-sample' => ['POST /settings/card-sample', fn (User $user): TestResponse => test()->postJson('/api/v1/settings/card-sample'), 200],
            'GET /favorites' => ['GET /favorites', function (User $user): TestResponse {
                test()->putJson('/api/v1/favorites/100001')->assertOk();

                return test()->getJson('/api/v1/favorites')->assertJsonCount(1, 'data');
            }, 200],
            'POST /listings/{number}/share' => ['POST /listings/{number}/share', function (User $user): TestResponse {
                config(['telegram.bot.username' => 'homi_contract_bot']);
                Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => 'prepared-1', 'expiration_date' => now()->addHour()->getTimestamp()]])]);

                return test()->postJson('/api/v1/listings/100001/share');
            }, 200],
            'PUT /favorites/{number}' => ['PUT /favorites/{number}', fn (User $user): TestResponse => test()->putJson('/api/v1/favorites/100001'), 200],

            'DELETE /favorites/{number}' => ['DELETE /favorites/{number}', function (User $user): TestResponse {
                test()->putJson('/api/v1/favorites/100001')->assertOk();

                return test()->deleteJson('/api/v1/favorites/100001');
            }, 200],
            'DELETE /hidden' => ['DELETE /hidden', fn (User $user): TestResponse => test()->deleteJson('/api/v1/hidden'), 204],
            'DELETE /hidden/authors/{id}' => ['DELETE /hidden/authors/{id}', function (User $user): TestResponse {
                self::onLegacyAuthors();
                $id = test()->putJson('/api/v1/listings/100001/blocked-author')->assertOk()->json('data.id');

                return test()->deleteJson("/api/v1/hidden/authors/{$id}");
            }, 204],
            'DELETE /hidden/listings/{number}' => ['DELETE /hidden/listings/{number}', fn (User $user): TestResponse => test()->deleteJson('/api/v1/hidden/listings/100001'), 204],
            'DELETE /history' => ['DELETE /history', fn (User $user): TestResponse => test()->deleteJson('/api/v1/history'), 204],
            'DELETE /listings/{number}/blocked-author' => ['DELETE /listings/{number}/blocked-author', function (User $user): TestResponse {
                self::onLegacyAuthors();
                test()->putJson('/api/v1/listings/100001/blocked-author')->assertOk();

                return test()->deleteJson('/api/v1/listings/100001/blocked-author');
            }, 204],
            'DELETE /listings/{number}/reports' => ['DELETE /listings/{number}/reports', function (User $user): TestResponse {
                test()->postJson('/api/v1/listings/100001/reports', ['reason' => 'rented'])->assertOk();

                return test()->deleteJson('/api/v1/listings/100001/reports');
            }, 204],
            'GET /hidden' => ['GET /hidden', function (User $user): TestResponse {
                self::onLegacyAuthors();
                test()->putJson('/api/v1/hidden/listings/100002')->assertNoContent();
                test()->putJson('/api/v1/listings/100001/blocked-author')->assertOk();

                $response = test()->getJson('/api/v1/hidden');
                expect($response->json('data.listings'))->not->toBeEmpty()->and($response->json('data.authors'))->not->toBeEmpty();

                return $response;
            }, 200],
            'GET /history' => ['GET /history', function (User $user): TestResponse {
                ListingView::query()->create(['user_id' => $user->id, 'listing_number' => 100001, 'first_viewed_at' => now(), 'last_viewed_at' => now()]);

                return test()->getJson('/api/v1/history');
            }, 200],
            'PUT /hidden/listings/{number}' => ['PUT /hidden/listings/{number}', fn (User $user): TestResponse => test()->putJson('/api/v1/hidden/listings/100001'), 204],
            'PUT /listings/{number}/blocked-author' => ['PUT /listings/{number}/blocked-author', function (User $user): TestResponse {
                self::onLegacyAuthors();

                return test()->putJson('/api/v1/listings/100001/blocked-author');
            }, 200],
            'POST /listings/{number}/reports' => ['POST /listings/{number}/reports', fn (User $user): TestResponse => test()->postJson('/api/v1/listings/100001/reports', ['reason' => 'rented']), 200],
            'POST /surveys/found' => ['POST /surveys/found', fn (User $user): TestResponse => test()->postJson('/api/v1/surveys/found', ['answer' => 'elsewhere', 'trigger' => 'pause']), 204],
            'POST /surveys/found/where' => ['POST /surveys/found/where', fn (User $user): TestResponse => test()->postJson('/api/v1/surveys/found/where', ['where' => 'olx']), 204],
            'POST /events' => ['POST /events', fn (User $user): TestResponse => test()->postJson('/api/v1/events', ['name' => 'app_launch', 'props' => ['src' => 'button']]), 204],
            'POST /auth/telegram' => ['POST /auth/telegram', fn (User $user): TestResponse => test()->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())]), 200],
            'POST /no-access' => ['POST /no-access', function (User $user): TestResponse {
                config(['access.mode' => 'private']);
                User::factory()->telegram()->create(['telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID]);

                return test()->postJson('/api/v1/no-access', ['init_data' => InitDataSigner::valid(now()->getTimestamp()), 'action' => 'shown', 'reason' => 'private', 'source' => 'share']);
            }, 204],

            'GET /radars' => ['GET /radars', function (User $user): TestResponse {
                Radar::factory()->for($user)->create();

                return test()->getJson('/api/v1/radars');
            }, 200],
            'POST /radars' => ['POST /radars', fn (User $user): TestResponse => test()->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700])), 201],
            'PUT /radars/{id}' => ['PUT /radars/{id}', function (User $user): TestResponse {
                $radar = Radar::factory()->for($user)->create();

                return test()->putJson("/api/v1/radars/{$radar->id}", RadarApi::body(['price_max' => 900]));
            }, 200],
            'PATCH /radars/{id}' => ['PATCH /radars/{id}', function (User $user): TestResponse {
                $radar = Radar::factory()->for($user)->create();

                return test()->patchJson("/api/v1/radars/{$radar->id}", ['mode' => 'digest']);
            }, 200],
            'DELETE /radars/{id}' => ['DELETE /radars/{id}', function (User $user): TestResponse {
                $radar = Radar::factory()->for($user)->create();

                return test()->deleteJson("/api/v1/radars/{$radar->id}");
            }, 200],
            'POST /radars/{id}/relax' => ['POST /radars/{id}/relax', function (User $user): TestResponse {
                $source = FakeListingSource::bind();
                $source->flow = new FlowEstimate(2, 7, [
                    new FlowOption('districts', 'Все районы', '≈3 в день', 30, SearchFilters::fromNormalised(FilterArrays::defaults())),
                ]);
                $id = test()->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700, 'districts' => ['yunusobod']]))->assertCreated()->json('data.radar.id');

                return test()->postJson("/api/v1/radars/{$id}/relax", ['code' => 'districts']);
            }, 200],

            'POST /listings/{number}/contact-request' => ['POST /listings/{number}/contact-request', function (User $user): TestResponse {
                $user->forceFill(['bot_chat_state' => BotChatState::Active])->save();
                RequestFixtures::listing(['number' => 10000001]);

                return test()->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($user));
            }, 201],

            'GET /owner/demand' => ['GET /owner/demand', fn (User $user): TestResponse => test()->getJson('/api/v1/owner/demand?city=tashkent&district=yunusobod&rooms=2&price=600&currency=USD'), 200],
            'GET /owner/place' => ['GET /owner/place', fn (User $user): TestResponse => test()->getJson('/api/v1/owner/place?lat=41.28512&lon=69.20345'), 200],
            'GET /owner/listings' => ['GET /owner/listings', function (User $user): TestResponse {
                OwnerListing::factory()->for($user)->filled()->create();

                return test()->getJson('/api/v1/owner/listings');
            }, 200],
            'GET /owner/listings/{id}' => ['GET /owner/listings/{id}', function (User $user): TestResponse {
                $listing = OwnerListing::factory()->for($user)->filled()->withPhone()->create();

                return test()->getJson("/api/v1/owner/listings/{$listing->id}");
            }, 200],
            'POST /owner/listings' => ['POST /owner/listings', fn (User $user): TestResponse => test()->postJson('/api/v1/owner/listings'), 201],
            'PATCH /owner/listings/{id}' => ['PATCH /owner/listings/{id}', function (User $user): TestResponse {
                $listing = OwnerListing::factory()->for($user)->filled()->create();

                return test()->patchJson("/api/v1/owner/listings/{$listing->id}", ['rooms' => 3, 'landmark' => null]);
            }, 200],
            'DELETE /owner/listings/{id}' => ['DELETE /owner/listings/{id}', function (User $user): TestResponse {
                $listing = OwnerListing::factory()->for($user)->create();

                return test()->deleteJson("/api/v1/owner/listings/{$listing->id}");
            }, 204],
            'PUT /owner/listings/{id}/contact-mode' => ['PUT /owner/listings/{id}/contact-mode', function (User $user): TestResponse {
                $listing = OwnerListing::factory()->for($user)->filled()->create();

                return test()->putJson("/api/v1/owner/listings/{$listing->id}/contact-mode", ['mode' => 'request']);
            }, 200],
            'POST /owner/listings/{id}/phone-request' => ['POST /owner/listings/{id}/phone-request', function (User $user): TestResponse {
                $listing = OwnerListing::factory()->for($user)->filled()->create();

                return test()->postJson("/api/v1/owner/listings/{$listing->id}/phone-request");
            }, 200],
            'POST /owner/listings/{id}/photos' => ['POST /owner/listings/{id}/photos', function (User $user): TestResponse {
                self::fakeOwnerDisks();
                $listing = OwnerListing::factory()->for($user)->create();

                return test()->post("/api/v1/owner/listings/{$listing->id}/photos", [
                    'file' => UploadedFile::fake()->createWithContent('photo.jpg', OwnerPhotoBytes::jpeg()),
                ], ['Accept' => 'application/json']);
            }, 201],
            'PUT /owner/listings/{id}/photos/order' => ['PUT /owner/listings/{id}/photos/order', function (User $user): TestResponse {
                self::fakeOwnerDisks();
                $listing = OwnerListing::factory()->for($user)->create();
                $first = OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => 1]);
                $second = OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => 2]);

                return test()->putJson("/api/v1/owner/listings/{$listing->id}/photos/order", ['ids' => [$second->id, $first->id]]);
            }, 200],
            'DELETE /owner/listings/{id}/photos/{photo}' => ['DELETE /owner/listings/{id}/photos/{photo}', function (User $user): TestResponse {
                self::fakeOwnerDisks();
                $listing = OwnerListing::factory()->for($user)->create();
                $photo = OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => 1]);

                return test()->deleteJson("/api/v1/owner/listings/{$listing->id}/photos/{$photo->id}");
            }, 200],
            'POST /owner/listings/{id}/publish' => ['POST /owner/listings/{id}/publish', function (User $user): TestResponse {
                self::fakeOwnerDisks();
                config(['contacts.author_key_secret' => str_repeat('k', 32)]);
                $listing = OwnerListing::factory()->for($user)->filled()->withPhone('+998905556677')->create();
                Storage::disk('local')->put('originals/'.$listing->id.'.jpg', OwnerPhotoBytes::jpeg());
                OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => 1, 'original_path' => 'originals/'.$listing->id.'.jpg']);

                return test()->postJson("/api/v1/owner/listings/{$listing->id}/publish");
            }, 200],
            'PUT /owner/listings/{id}/status' => ['PUT /owner/listings/{id}/status', function (User $user): TestResponse {
                $listing = OwnerListing::factory()->for($user)->withPhone()->active()->create();

                return test()->putJson("/api/v1/owner/listings/{$listing->id}/status", ['status' => 'paused']);
            }, 200],
            'GET /owner/listings/{id}/requests' => ['GET /owner/listings/{id}/requests', function (User $user): TestResponse {
                $listing = OwnerListing::factory()->for($user)->withPhone()->active()->create();
                ContactRequest::factory()->on($listing)->create();

                return test()->getJson("/api/v1/owner/listings/{$listing->id}/requests");
            }, 200],
            'POST /owner/requests/{id}/answer' => ['POST /owner/requests/{id}/answer', function (User $user): TestResponse {
                $listing = OwnerListing::factory()->for($user)->withPhone()->active()->create();
                $request = ContactRequest::factory()->on($listing)->create();

                return test()->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => 'decline']);
            }, 200],
            'PUT /owner/waitlist' => ['PUT /owner/waitlist', fn (User $user): TestResponse => test()->putJson('/api/v1/owner/waitlist'), 204],

            'POST /media' => ['POST /media', function (User $user): TestResponse {
                self::fakeMediaDisks();

                return test()->postJson('/api/v1/media', ['file' => UploadedFile::fake()->image('flat.jpg', 1200, 800), 'visibility' => 'public']);
            }, 201],
            'GET /media/{media}' => ['GET /media/{media}', function (User $user): TestResponse {
                self::fakeMediaDisks();
                $media = MediaFile::factory()->ready()->create();
                $media->attachOwner($user);

                return test()->getJson("/api/v1/media/{$media->id}");
            }, 200],
            'DELETE /media/{media}' => ['DELETE /media/{media}', function (User $user): TestResponse {
                self::fakeMediaDisks();
                $media = MediaFile::factory()->ready()->create();
                $media->attachOwner($user);

                return test()->deleteJson("/api/v1/media/{$media->id}");
            }, 204],
            'POST /media/presign' => ['POST /media/presign', function (User $user): TestResponse {
                self::fakeMediaDisks();
                // The signing is local: nothing is sent to the endpoint.
                config([
                    'filesystems.disks.s3_contract_tmp' => [
                        'driver' => 's3',
                        'key' => 'test-key',
                        'secret' => 'test-secret',
                        'region' => 'us-east-1',
                        'bucket' => 'homi-contract-tmp',
                        'endpoint' => 'http://127.0.0.1:9',
                        'use_path_style_endpoint' => true,
                    ],
                    'media.disks.tmp' => 's3_contract_tmp',
                ]);

                return test()->postJson('/api/v1/media/presign', ['filename' => 'flat.jpg', 'mime' => 'image/jpeg', 'bytes' => 123_456]);
            }, 201],
            'POST /media/register' => ['POST /media/register', function (User $user): TestResponse {
                self::fakeMediaDisks();
                $key = "uploads/user/{$user->id}/01JTESTULID.jpg";
                Storage::disk('tmp')->put($key, UploadedFile::fake()->image('pre.jpg', 500, 300)->getContent());

                return test()->postJson('/api/v1/media/register', ['key' => $key, 'visibility' => 'public']);
            }, 201],
        ];
    }

    /** Reads the author of a listing from its card, which the stub driver cannot give. */
    private static function onLegacyAuthors(): void
    {
        config(['contacts.author_key_secret' => 'contract-samples-secret-of-32-bytes']);
        Feature::globally()->activate('source.listings.card', ['everyone' => 'legacy']);
    }

    /** The disks the owner's photos are written to. */
    private static function fakeOwnerDisks(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config(['media.disks.private' => 'local', 'media.disks.public' => 'public', 'media.public_url' => 'https://cdn.homi.test']);
    }

    /** The disks of the media module. */
    private static function fakeMediaDisks(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('tmp');
        Queue::fake();
        config(['media.public_url' => 'https://cdn.homi.test']);
    }
}
