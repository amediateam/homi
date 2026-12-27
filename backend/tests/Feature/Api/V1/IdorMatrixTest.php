<?php

use App\Enums\ContactRequestStatus;
use App\Enums\Identity\BotChatState;
use App\Enums\OwnerListingStatus;
use App\Enums\Personal\FoundAnswerType;
use App\Enums\Personal\FoundTrigger;
use App\Enums\Personal\HiddenReason;
use App\Enums\Personal\ReportReason;
use App\Events\Owner\OwnerListingEdited;
use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Events\Requests\ContactRequested;
use App\Events\Requests\RequestAnswered;
use App\Models\AccessGrant;
use App\Models\ActionLogEntry;
use App\Models\BlockedAuthor;
use App\Models\ContactRequest;
use App\Models\Favorite;
use App\Models\FoundAnswer;
use App\Models\HiddenListing;
use App\Models\ListingRef;
use App\Models\ListingView;
use App\Models\ListingVote;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\OwnerWaitlistEntry;
use App\Models\Radar;
use App\Models\User;
use App\Services\Delivery\FilterSetRegistry;
use App\Services\Identity\SettingsService;
use App\Services\Sources\Data\ListingDetails;
use Database\Factories\OwnerListingFactory;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\OwnerPhotoBytes;
use Tests\Support\RadarApi;
use Tests\Support\RequestFixtures;
use Tests\Support\Telegram\FakeBotApi;

/*
 * The authorisation and IDOR matrix (WP-44, WP-70, `15` §3.1, SEC-REQ-014, SEC-REQ-006; brief decision 15): one row per
 * bearer route — every route behind Sanctum, however its guards are declared (`idorBehindSanctum()`) — with the
 * actors of `15` §3.1:
 *
 * - no token → `401 unauthenticated` on every row; the user routes refuse a blocked user with `403 access_denied`;
 * - a real row runs the owner (`A`), another user (`B`) and an unknown id against HOMI's rows: B's call answers B's own
 *   data and leaves A's rows as they were, a foreign id answers exactly as an unknown one (status, body, queries), an
 *   unknown listing number is `404` where the route looks the listing up; the owner cabinet's routes with an id go
 *   through `idorForeignLikeUnknown()`, and `OwnerIdorMatrixTest` and `RequestIdorTest` hold more states of them;
 * - a media row points at the ownership tests of WP-00 (`MediaOwnershipTest`), which hold B, the unknown id and the
 *   query count for the five `api.v1.media.*` routes;
 * - an intake row points at `IntakeAccessTest`: the owner of a pushed listing is its source.
 *
 * A coverage case walks `Route::getRoutes()` and fails on a bearer route without a row, and on a row without its route.
 * The listings live on the stub driver; an author is filed in `listing_refs` where a row needs one.
 */

const IDOR_UNKNOWN_ULID = '01JF0000000000000000000000';

const IDOR_AUTHOR = 'source:idor_channel';

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/**
 * Whether the route sits behind Sanctum: one of its middleware is `Authenticate` (or a subclass of it) with `sanctum`
 * among its guards — `auth:sanctum`, `auth:sanctum,web`, `Authenticate::using('web', 'sanctum')`, the class name.
 */
function idorBehindSanctum(Route $route): bool
{
    foreach (Router::gatherRouteMiddleware($route) as $middleware) {
        if (! is_string($middleware)) {
            continue;
        }

        [$class, $guards] = array_pad(explode(':', $middleware, 2), 2, '');

        if (is_a($class, Authenticate::class, true) && in_array('sanctum', explode(',', $guards), true)) {
            return true;
        }
    }

    return false;
}

/**
 * Every bearer route by name, as its method and an address with sample parameters (a listing number, a ULID).
 *
 * @return array<string, array{0: string, 1: string}>
 */
function idorBearerRoutes(): array
{
    $routes = [];

    foreach (Router::getRoutes()->getRoutes() as $route) {
        if (! $route instanceof Route || ! idorBehindSanctum($route)) {
            continue;
        }

        $method = collect($route->methods())->first(fn (string $method): bool => $method !== 'HEAD');
        $uri = preg_replace_callback('/\{(\w+)\??\}/', fn (array $match): string => $match[1] === 'number' ? '100012' : IDOR_UNKNOWN_ULID, $route->uri());
        $routes[(string) ($route->getName() ?? "{$method} {$route->uri()}")] = [(string) $method, '/'.$uri];
    }

    ksort($routes);

    return $routes;
}

/**
 * The rows by route name. A real row runs here. Media and intake rows name their ownership tests.
 *
 * @return array<string, array{0: 'real'|'media'|'intake', 1: Closure(User, User): void|string}>
 */
function idorMatrix(): array
{
    $media = [
        'api.v1.media.show' => 'returns 404 when another user shows a media file',
        'api.v1.media.destroy' => 'returns 404 when another user deletes a media file and keeps it intact',
        'api.v1.media.store' => 'deletes only the caller reference when two owners share the bytes',
        'api.v1.media.presign' => 'issues presign keys under the actor type prefix',
        'api.v1.media.register' => 'refuses to register an upload under another actor type prefix',
    ];

    return [
        ...array_map(fn (string $test): array => ['media', $test], $media),
        ...array_map(fn (Closure $row): array => ['real', $row], [...idorRealRows(), ...idorOwnerRows()]),
        'api.v1.intake.listings.store' => ['intake', 'scopes a pushed listing and its idempotency key to the source'],
        'api.v1.intake.listings.show' => ['intake', 'answers 404 for a listing held by another source'],
    ];
}

/**
 * The real rows: each runs the owner, another user and an unknown id against HOMI's rows.
 *
 * @return array<string, Closure(User, User): void>
 */
function idorRealRows(): array
{
    return [
        'api.v1.me.show' => function (User $owner, User $other): void {
            idorAs($owner);
            test()->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.analytics.distinct_id', $owner->analytics_distinct_id);
            idorAs($other);
            test()->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.analytics.distinct_id', $other->analytics_distinct_id);
        },
        'api.v1.settings.show' => function (User $owner, User $other): void {
            idorAs($owner);
            test()->patchJson('/api/v1/settings', ['currency' => 'UZS'])->assertOk();
            idorAs($other);
            test()->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.currency', 'USD');
            idorAs($owner);
            test()->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.currency', 'UZS');
        },
        'api.v1.settings.update' => function (User $owner, User $other): void {
            idorAs($owner);
            test()->patchJson('/api/v1/settings', ['currency' => 'UZS'])->assertOk();
            idorAs($other);
            test()->patchJson('/api/v1/settings', ['currency' => 'USD', 'theme' => 'dark'])->assertOk();
            idorAs($owner);
            test()->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.currency', 'UZS')->assertJsonPath('data.theme', 'auto');
        },
        'api.v1.events.store' => function (User $owner, User $other): void {
            idorAs($owner);
            test()->postJson('/api/v1/events', ['name' => 'listing_shared', 'props' => ['listing_id' => 100012]])->assertNoContent();
            idorAs($other);
            test()->postJson('/api/v1/events', ['name' => 'listing_shared', 'props' => ['listing_id' => 100013]])->assertNoContent();
            expect(ActionLogEntry::query()->orderBy('id')->get()->map(fn (ActionLogEntry $row): array => [$row->user_id, $row->props['listing_id']])->all())
                ->toBe([[$owner->id, 100012], [$other->id, 100013]]);
        },
        'api.v1.listings.index' => fn (User $owner, User $other) => idorListingRead('/api/v1/listings?city=tashkent&deal=rent_long', $owner, $other),
        'api.v1.listings.count' => fn (User $owner, User $other) => idorListingRead('/api/v1/listings/count?city=tashkent&deal=rent_long', $owner, $other),
        'api.v1.listings.new' => fn (User $owner, User $other) => idorListingRead('/api/v1/listings/new?city=tashkent&deal=rent_long&since=1', $owner, $other),
        'api.v1.listings.flow' => fn (User $owner, User $other) => idorListingRead('/api/v1/listings/flow?city=tashkent&deal=rent_long', $owner, $other),
        'api.v1.listings.map' => fn (User $owner, User $other) => idorListingRead('/api/v1/listings/map?city=tashkent&deal=rent_long', $owner, $other),
        'api.v1.listings.show' => function (User $owner, User $other): void {
            Favorite::factory()->for($owner)->create(['listing_number' => 100012]);
            idorAs($owner);
            test()->getJson('/api/v1/listings/100012')->assertOk()->assertJsonPath('data.favorite', true);
            idorAs($other);
            test()->getJson('/api/v1/listings/100012')->assertOk()->assertJsonPath('data.favorite', false)->assertJsonPath('data.viewed', true);
            test()->getJson('/api/v1/listings/999404')->assertNotFound()->assertJsonPath('code', 'not_found');
            expect(ListingView::query()->where('user_id', $owner->id)->pluck('listing_number')->all())->toBe([100012]);
        },
        'api.v1.listings.contact' => fn (User $owner, User $other) => idorCardAction('contact', $owner, $other),
        'api.v1.listings.translation' => fn (User $owner, User $other) => idorCardAction('translation', $owner, $other),
        'api.v1.listings.share' => function (User $owner, User $other): void {
            config(['telegram.bot.username' => 'homi_idor_bot']);
            Http::fake(['api.telegram.org/*' => fn (HttpRequest $request) => Http::response(['ok' => true, 'result' => [
                'id' => 'prepared-'.$request['user_id'], 'expiration_date' => now()->addHour()->getTimestamp(),
            ]])]);
            $owner->forceFill(['telegram_user_id' => 111_000_001])->save();
            $other->forceFill(['telegram_user_id' => 111_000_002])->save();
            idorAs($owner);
            test()->postJson('/api/v1/listings/100012/share')->assertOk()->assertJsonPath('data.prepared_message_id', 'prepared-111000001');
            idorAs($other);
            test()->postJson('/api/v1/listings/100012/share')->assertOk()->assertJsonPath('data.prepared_message_id', 'prepared-111000002');
            test()->postJson('/api/v1/listings/999404/share')->assertNotFound()->assertJsonPath('code', 'not_found');
        },
        'api.v1.favorites.index' => function (User $owner, User $other): void {
            Favorite::factory()->for($owner)->create(['listing_number' => 100012]);
            Favorite::factory()->for($other)->create(['listing_number' => 100013]);
            idorAs($other);
            expect(array_column(test()->getJson('/api/v1/favorites')->assertOk()->json('data'), 'number'))->toBe([100013]);
        },
        'api.v1.favorites.update' => function (User $owner, User $other): void {
            Favorite::factory()->for($owner)->create(['listing_number' => 100012]);
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->putJson('/api/v1/favorites/100012')->assertOk()->assertJsonPath('data.favorite', true);
            test()->putJson('/api/v1/favorites/100013')->assertOk();
            test()->putJson('/api/v1/favorites/999404')->assertNotFound()->assertJsonPath('code', 'not_found');
            expect(idorRowsOf($owner))->toBe($before)
                ->and(Favorite::query()->where('user_id', $other->id)->orderBy('listing_number')->pluck('listing_number')->all())->toBe([100012, 100013]);
        },
        'api.v1.favorites.destroy' => function (User $owner, User $other): void {
            Favorite::factory()->for($owner)->create(['listing_number' => 100012]);
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->deleteJson('/api/v1/favorites/100012')->assertOk()->assertJsonPath('data.favorite', false);
            expect(idorRowsOf($owner))->toBe($before);
        },
        'api.v1.history.index' => function (User $owner, User $other): void {
            ListingView::factory()->for($owner)->create(['listing_number' => 100012]);
            idorAs($other);
            test()->getJson('/api/v1/history')->assertOk()->assertJsonPath('data', []);
        },
        'api.v1.history.destroy' => function (User $owner, User $other): void {
            ListingView::factory()->for($owner)->create(['listing_number' => 100012]);
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->deleteJson('/api/v1/history')->assertNoContent();
            expect(idorRowsOf($owner))->toBe($before);
        },
        'api.v1.hidden.listings.update' => function (User $owner, User $other): void {
            HiddenListing::factory()->for($owner)->create(['listing_number' => 100013]);
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->putJson('/api/v1/hidden/listings/100012')->assertNoContent();
            test()->putJson('/api/v1/hidden/listings/999404')->assertNotFound()->assertJsonPath('code', 'not_found');
            expect(idorRowsOf($owner))->toBe($before)
                ->and(HiddenListing::query()->where('user_id', $other->id)->pluck('listing_number')->all())->toBe([100012]);
        },
        'api.v1.hidden.listings.destroy' => function (User $owner, User $other): void {
            HiddenListing::factory()->for($owner)->create(['listing_number' => 100012]);
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->deleteJson('/api/v1/hidden/listings/100012')->assertNoContent();
            expect(idorRowsOf($owner))->toBe($before);
        },
        'api.v1.listings.blocked-author.update' => function (User $owner, User $other): void {
            ListingRef::factory()->ofAuthor(IDOR_AUTHOR, 'source')->create(['listing_number' => 100012]);
            idorAs($owner);
            $mine = test()->putJson('/api/v1/listings/100012/blocked-author')->assertOk()->json('data.id');
            $before = idorRowsOf($owner);
            idorAs($other);
            $theirs = test()->putJson('/api/v1/listings/100012/blocked-author')->assertOk()->json('data.id');
            test()->putJson('/api/v1/listings/999404/blocked-author')->assertNotFound()->assertJsonPath('code', 'not_found');
            expect($theirs)->not->toBe($mine)
                ->and(idorRowsOf($owner))->toBe($before)
                ->and(BlockedAuthor::query()->where('user_id', $other->id)->sole()->id)->toBe($theirs);
        },
        'api.v1.listings.blocked-author.destroy' => function (User $owner, User $other): void {
            ListingRef::factory()->ofAuthor(IDOR_AUTHOR, 'source')->create(['listing_number' => 100012]);
            BlockedAuthor::factory()->for($owner)->create(['author_key' => IDOR_AUTHOR, 'kind' => 'source', 'label' => '@idor_channel']);
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->deleteJson('/api/v1/listings/100012/blocked-author')->assertNoContent();
            expect(idorRowsOf($owner))->toBe($before);
        },
        'api.v1.hidden.index' => function (User $owner, User $other): void {
            HiddenListing::factory()->for($owner)->create(['listing_number' => 100012]);
            BlockedAuthor::factory()->for($owner)->create(['author_key' => IDOR_AUTHOR, 'kind' => 'source', 'label' => '@idor_channel']);
            HiddenListing::factory()->for($other)->create(['listing_number' => 100013]);
            idorAs($other);
            $overview = test()->getJson('/api/v1/hidden')->assertOk()->json('data');
            expect(array_column($overview['listings'], 'number'))->toBe([100013])
                ->and($overview['authors'])->toBe([]);
        },
        'api.v1.hidden.authors.destroy' => function (User $owner, User $other): void {
            $entry = BlockedAuthor::factory()->for($owner)->create(['author_key' => IDOR_AUTHOR, 'kind' => 'source', 'label' => '@idor_channel']);
            idorAs($other);
            // The first request also reads the caller's standing at the access gate, which is then kept.
            test()->getJson('/api/v1/hidden')->assertOk();
            [$foreign, $foreignQueries] = idorCounted(fn (): TestResponse => test()->deleteJson("/api/v1/hidden/authors/{$entry->id}"));
            [$unknown, $unknownQueries] = idorCounted(fn (): TestResponse => test()->deleteJson('/api/v1/hidden/authors/'.IDOR_UNKNOWN_ULID));
            $foreign->assertNotFound()->assertJsonPath('code', 'not_found');
            expect($foreign->getContent())->toBe($unknown->getContent())
                ->and($foreign->status())->toBe($unknown->status())
                ->and($foreignQueries)->toBe($unknownQueries)
                ->and(BlockedAuthor::query()->find($entry->id))->not->toBeNull();
            test()->deleteJson('/api/v1/hidden/authors/100012')->assertNotFound();
            idorAs($owner);
            test()->deleteJson("/api/v1/hidden/authors/{$entry->id}")->assertNoContent();
            test()->deleteJson("/api/v1/hidden/authors/{$entry->id}")->assertNotFound();
        },
        'api.v1.hidden.destroy' => function (User $owner, User $other): void {
            HiddenListing::factory()->for($owner)->create(['listing_number' => 100012]);
            BlockedAuthor::factory()->for($owner)->create(['author_key' => IDOR_AUTHOR, 'kind' => 'source', 'label' => '@idor_channel']);
            HiddenListing::factory()->for($other)->create(['listing_number' => 100013]);
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->deleteJson('/api/v1/hidden')->assertNoContent();
            expect(idorRowsOf($owner))->toBe($before)
                ->and(HiddenListing::query()->where('user_id', $other->id)->count())->toBe(0);
        },
        'api.v1.listings.reports.store' => function (User $owner, User $other): void {
            idorAs($owner);
            test()->postJson('/api/v1/listings/100012/reports', ['reason' => 'fraud'])->assertOk();
            $before = idorRowsOf($owner);
            idorAs($other);
            foreach (['rented', 'agent', 'wrong_data', 'fraud'] as $reason) {
                test()->postJson('/api/v1/listings/100012/reports', ['reason' => $reason])->assertOk();
            }
            test()->postJson('/api/v1/listings/999404/reports', ['reason' => 'rented'])->assertNotFound()->assertJsonPath('code', 'not_found');
            expect(idorRowsOf($owner))->toBe($before)
                ->and(ListingVote::query()->where('user_id', $other->id)->count())->toBe(4);
        },
        'api.v1.listings.reports.destroy' => function (User $owner, User $other): void {
            idorAs($owner);
            test()->postJson('/api/v1/listings/100012/reports', ['reason' => 'rented'])->assertOk();
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->deleteJson('/api/v1/listings/100012/reports')->assertNoContent();
            test()->deleteJson('/api/v1/listings/999404/reports')->assertNotFound()->assertJsonPath('code', 'not_found');
            expect(idorRowsOf($owner))->toBe($before)
                ->and(ListingVote::query()->where('user_id', $owner->id)->sole()->reason)->toBe(ReportReason::Rented)
                ->and(HiddenListing::query()->where('user_id', $owner->id)->sole()->reason)->toBe(HiddenReason::ReportRented);
        },
        'api.v1.surveys.found.store' => function (User $owner, User $other): void {
            FoundAnswer::factory()->for($owner)->create(['answer' => FoundAnswerType::Elsewhere, 'trigger' => FoundTrigger::Pause]);
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->postJson('/api/v1/surveys/found', ['answer' => 'homi', 'trigger' => 'delete'])->assertNoContent();
            expect(idorRowsOf($owner))->toBe($before)
                ->and(FoundAnswer::query()->where('user_id', $other->id)->count())->toBe(1);
        },
        'api.v1.surveys.found.where' => function (User $owner, User $other): void {
            FoundAnswer::factory()->for($owner)->create(['answer' => FoundAnswerType::Elsewhere, 'trigger' => FoundTrigger::Pause, 'where' => null]);
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->postJson('/api/v1/surveys/found/where', ['where' => 'olx'])->assertNoContent();
            expect(idorRowsOf($owner))->toBe($before)
                ->and(FoundAnswer::query()->where('user_id', $other->id)->sole()->answer)->toBeNull();
        },
        'api.v1.radars.index' => function (User $owner, User $other): void {
            $radar = Radar::factory()->for($owner)->create();
            idorAs($other);
            test()->getJson('/api/v1/radars')->assertOk()->assertJsonPath('data', []);
            test()->getJson('/api/v1/radars?include=previews')->assertOk()->assertJsonPath('data', []);
            idorAs($owner);
            test()->getJson('/api/v1/radars')->assertOk()->assertJsonPath('data.0.id', $radar->id);
        },
        'api.v1.radars.store' => function (User $owner, User $other): void {
            idorAs($owner);
            test()->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700]))->assertCreated();
            $before = idorRowsOf($owner);
            idorAs($other);
            $theirs = test()->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700]))->assertCreated()->assertJsonPath('data.kind', 'created');
            expect(idorRowsOf($owner))->toBe($before)
                ->and(Radar::query()->where('user_id', $other->id)->pluck('id')->all())->toBe([$theirs->json('data.radar.id')]);
        },
        'api.v1.radars.update' => fn (User $owner, User $other) => RadarApi::assertForeignLikeUnknown($owner, Radar::factory()->for($owner)->create(), 'PUT', '', RadarApi::body(['price_max' => 908])),
        'api.v1.radars.patch' => fn (User $owner, User $other) => RadarApi::assertForeignLikeUnknown($owner, Radar::factory()->for($owner)->create(), 'PATCH', '', ['active' => false]),
        'api.v1.radars.destroy' => fn (User $owner, User $other) => RadarApi::assertForeignLikeUnknown($owner, Radar::factory()->for($owner)->create(), 'DELETE', '', []),
        'api.v1.radars.relax' => fn (User $owner, User $other) => RadarApi::assertForeignLikeUnknown($owner, Radar::factory()->for($owner)->create(), 'POST', '/relax', ['code' => 'price_more']),
    ];
}

/**
 * The real rows of the owner cabinet (WP-84), its requests (WP-85) and the card sample (WP-53, WP-57). A `user_id` in
 * the call names the other person on purpose: the caller comes from the token only.
 *
 * @return array<string, Closure(User, User): void>
 */
function idorOwnerRows(): array
{
    return [
        'api.v1.settings.card-sample' => function (User $owner, User $other): void {
            foreach ([[$owner, 111_000_001], [$other, 111_000_002]] as [$user, $chat]) {
                $user->forceFill(['telegram_user_id' => $chat, 'bot_chat_state' => BotChatState::Active])->save();
                app(SettingsService::class)->patch($user, ['city' => 'tashkent']);
            }
            CardFixtures::media();
            $bot = FakeBotApi::install();
            $source = FakeListingSource::bind()->withItems([100012 => []]);
            $source->details = fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details([
                'number' => $number,
                'photos' => ['preview' => [], 'items' => [CardFixtures::MEDIA.'/sample.jpg'], 'count' => 1, 'cover' => null],
            ]));
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->postJson('/api/v1/settings/card-sample', ['user_id' => $owner->id])->assertOk()->assertJsonPath('data.sent', true);
            expect(array_map(intval(...), array_column(array_column($bot->calls(), 1), 'chat_id')))->toBe([111_000_002])
                ->and(idorRowsOf($owner))->toBe($before)
                ->and(DB::table('bot_listing_messages')->pluck('user_id')->all())->toBe([$other->id]);
        },
        'api.v1.owner.listings.index' => function (User $owner, User $other): void {
            $mine = idorOwnerListing($owner);
            $theirs = OwnerListing::factory()->for($other)->create();
            idorAs($other);
            expect(test()->getJson("/api/v1/owner/listings?user_id={$owner->id}")->assertOk()->json('data.items.*.id'))->toBe([$theirs->id]);
            idorAs($owner);
            expect(test()->getJson('/api/v1/owner/listings')->assertOk()->json('data.items.*.id'))->toBe([$mine->id]);
        },
        'api.v1.owner.listings.show' => fn (User $owner, User $other) => idorOwnerForm($owner, $other, 'GET', ''),
        'api.v1.owner.listings.store' => function (User $owner, User $other): void {
            $draft = OwnerListing::factory()->for($owner)->create();
            $before = idorRowsOf($owner);
            idorAs($other);
            $theirs = test()->postJson('/api/v1/owner/listings', ['user_id' => $owner->id])->assertCreated()->json('data.id');
            test()->postJson('/api/v1/owner/listings')->assertOk()->assertJsonPath('data.id', $theirs);
            expect($theirs)->not->toBe($draft->id)
                ->and(idorRowsOf($owner))->toBe($before)
                ->and(OwnerListing::query()->where('user_id', $other->id)->sole()->id)->toBe($theirs);
            idorAs($owner);
            test()->postJson('/api/v1/owner/listings')->assertOk()->assertJsonPath('data.id', $draft->id);
        },
        'api.v1.owner.listings.update' => fn (User $owner, User $other) => idorOwnerForm($owner, $other, 'PATCH', '', ['rooms' => 4, 'description' => 'Changed']),
        'api.v1.owner.listings.destroy' => function (User $owner, User $other): void {
            $draft = OwnerListing::factory()->for($owner)->filled()->create();
            idorForeignLikeUnknown($owner, $other, $draft->id, fn (string $id): array => ['DELETE', "/api/v1/owner/listings/{$id}"], 204);
            expect(OwnerListing::query()->find($draft->id))->toBeNull();
        },
        'api.v1.owner.listings.status' => fn (User $owner, User $other) => idorOwnerForm($owner, $other, 'PUT', '/status', ['status' => 'paused']),
        'api.v1.owner.listings.contact-mode' => fn (User $owner, User $other) => idorOwnerForm($owner, $other, 'PUT', '/contact-mode', ['mode' => 'phone']),
        'api.v1.owner.listings.photos.store' => function (User $owner, User $other): void {
            $listing = idorOwnerListing($owner);
            $files = Storage::disk('local')->allFiles();
            $call = fn (string $id): array => ['POST', "/api/v1/owner/listings/{$id}/photos", ['file' => UploadedFile::fake()->createWithContent('p.jpg', OwnerPhotoBytes::jpeg())]];
            idorAs($other);
            test()->json(...$call($listing->id))->assertNotFound();
            expect(Storage::disk('local')->allFiles())->toBe($files);
            idorForeignLikeUnknown($owner, $other, $listing->id, $call, 201);
        },
        'api.v1.owner.listings.photos.order' => function (User $owner, User $other): void {
            $listing = idorOwnerListing($owner);
            OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => 2]);
            $ids = $listing->photos()->reorder('position', 'desc')->pluck('id')->all();
            idorForeignLikeUnknown($owner, $other, $listing->id, fn (string $id): array => ['PUT', "/api/v1/owner/listings/{$id}/photos/order", ['ids' => $ids]], 200);
        },
        'api.v1.owner.listings.photos.destroy' => function (User $owner, User $other): void {
            $listing = idorOwnerListing($owner);
            $photo = $listing->photos()->sole();
            $before = idorRowsOf($owner);
            idorAs($other);
            $theirs = OwnerListing::factory()->for($other)->create();
            test()->deleteJson("/api/v1/owner/listings/{$theirs->id}/photos/{$photo->id}")->assertNotFound()->assertJsonPath('code', 'not_found');
            expect(idorRowsOf($owner))->toBe($before);
            $second = OwnerListing::factory()->for($owner)->create();
            idorAs($owner);
            test()->deleteJson("/api/v1/owner/listings/{$second->id}/photos/{$photo->id}")->assertNotFound()->assertJsonPath('code', 'not_found');
            idorForeignLikeUnknown($owner, $other, $listing->id, fn (string $id): array => ['DELETE', "/api/v1/owner/listings/{$id}/photos/{$photo->id}"], 200);
            expect($listing->photos()->count())->toBe(0);
        },
        'api.v1.owner.listings.phone-request' => fn (User $owner, User $other) => idorOwnerForm($owner, $other, 'POST', '/phone-request'),
        'api.v1.owner.listings.publish' => function (User $owner, User $other): void {
            $draft = idorOwnerListing($owner, OwnerListing::factory()->filled()->withPhone('+998905556677'));
            idorForeignLikeUnknown($owner, $other, $draft->id, fn (string $id): array => ['POST', "/api/v1/owner/listings/{$id}/publish"], 200);
            expect($draft->fresh()?->status)->toBe(OwnerListingStatus::Active);
        },
        'api.v1.owner.place' => function (User $owner, User $other): void {
            $uri = '/api/v1/owner/place?lat='.OwnerListingFactory::LAT.'&lon='.OwnerListingFactory::LON;
            idorAs($other);
            $answer = test()->getJson($uri)->assertOk()->assertJsonPath('data', ['city' => 'tashkent', 'district_code' => 'chilonzor'])->json();
            idorOwnerListing($owner);
            $before = idorRowsOf($owner);
            expect(test()->getJson($uri)->assertOk()->json())->toBe($answer)
                ->and(idorRowsOf($owner))->toBe($before);
        },
        'api.v1.owner.demand' => function (User $owner, User $other): void {
            config(['radar.creation_enabled' => true]);
            foreach (range(700, 704) as $price) {
                app(FilterSetRegistry::class)->sync(Radar::factory()->for($owner)->filters(['rooms_min' => 2, 'price_max' => $price])->create());
            }
            $uri = '/api/v1/owner/demand?city=tashkent&rooms=2&price=600&currency=USD&user_id=';
            idorAs($owner);
            test()->getJson($uri.$other->id)->assertOk()->assertJsonPath('data.count', 0);
            idorAs($other);
            test()->getJson($uri.$owner->id)->assertOk()->assertJsonPath('data.count', 5);
        },
        'api.v1.owner.waitlist.update' => function (User $owner, User $other): void {
            idorAs($other);
            test()->putJson('/api/v1/owner/waitlist', ['user_id' => $owner->id])->assertNoContent();
            expect(OwnerWaitlistEntry::query()->pluck('user_id')->all())->toBe([$other->id]);
        },
        'api.v1.owner.listings.requests.index' => function (User $owner, User $other): void {
            $listing = idorOwnerListing($owner);
            $request = ContactRequest::factory()->on($listing)->create();
            idorForeignLikeUnknown($owner, $other, $listing->id, fn (string $id): array => ['GET', "/api/v1/owner/listings/{$id}/requests"], 200);
            expect(test()->getJson("/api/v1/owner/listings/{$listing->id}/requests")->json('data.*.id'))->toBe([$request->id]);
        },
        'api.v1.owner.requests.answer' => function (User $owner, User $other): void {
            $seeker = User::factory()->create();
            $request = ContactRequest::factory()->on(idorOwnerListing($owner))->create(['seeker_id' => $seeker->id]);
            $call = fn (string $id): array => ['POST', "/api/v1/owner/requests/{$id}/answer", ['action' => 'give']];
            idorAs($seeker);
            test()->json(...$call($request->id))->assertNotFound()->assertJsonPath('code', 'not_found');
            idorForeignLikeUnknown($owner, $other, $request->id, $call, 200);
            expect($request->fresh()?->status)->toBe(ContactRequestStatus::Given);
        },
        'api.v1.listings.contact-request.store' => function (User $owner, User $other): void {
            Event::fake([ContactRequested::class]);
            RequestFixtures::listing(['number' => 10000001]);
            RequestFixtures::listing(['number' => 10000002], $other);
            foreach ([[$owner, 111_000_001], [$other, 111_000_002]] as [$user, $chat]) {
                $user->forceFill(['telegram_user_id' => $chat, 'bot_chat_state' => BotChatState::Active])->save();
            }
            $uri = fn (int $number): string => "/api/v1/listings/{$number}/contact-request";
            $as = fn (User $user, string $name): array => RequestFixtures::body($user, ['init_data' => RequestFixtures::initData($user, ['user' => ['first_name' => $name]])]);
            idorAs($owner);
            test()->postJson($uri(10000001), $as($owner, 'Aziza'))->assertCreated();
            $before = idorRowsOf($owner);
            idorAs($other);
            test()->postJson($uri(10000001), $as($owner, 'Aziza'))->assertUnprocessable()->assertJsonValidationErrors(['init_data']);
            test()->postJson($uri(10000002), $as($other, 'Botir'))->assertConflict()->assertJsonPath('code', 'own_listing');
            test()->postJson($uri(10999999), $as($other, 'Botir'))->assertNotFound()->assertJsonPath('code', 'not_found');
            test()->postJson($uri(10000001), ['seeker_id' => $owner->id, ...$as($other, 'Botir')])->assertCreated();
            $theirs = ContactRequest::query()->where('seeker_id', $other->id)->sole();
            expect($theirs->only(['listing_number', 'seeker_first_name']))->toBe(['listing_number' => 10000001, 'seeker_first_name' => 'Botir'])
                ->and(idorRowsOf($owner))->toBe($before);
        },
    ];
}

/** A listing of the user with one stored photo: published with a confirmed number, unless the factory says otherwise. */
function idorOwnerListing(User $user, ?OwnerListingFactory $factory = null): OwnerListing
{
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
    Event::fake([OwnerListingPublished::class, OwnerListingHeld::class, OwnerListingWithdrawn::class, OwnerListingEdited::class, RequestAnswered::class]);
    config([
        'media.disks.private' => 'local', 'media.disks.public' => 'public', 'owner.allowed_ids' => [],
        'contacts.author_key_secret' => str_repeat('k', 32),
    ]);
    $listing = ($factory ?? OwnerListing::factory()->active()->withPhone())->for($user)->create();
    $original = "originals/{$listing->id}.jpg";
    Storage::disk('local')->put($original, OwnerPhotoBytes::jpeg());
    OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => 1, 'original_path' => $original]);

    return $listing;
}

/**
 * An owner method on a published listing of the owner, answered `200` to him and `404` to anyone else.
 *
 * @param  array<string, mixed>  $body
 */
function idorOwnerForm(User $owner, User $other, string $method, string $suffix, array $body = []): void
{
    idorForeignLikeUnknown($owner, $other, idorOwnerListing($owner)->id, fn (string $id): array => [$method, "/api/v1/owner/listings/{$id}{$suffix}", $body], 200);
}

/**
 * The other user's call on the owner's id answers exactly as his call on an unknown id — status, body and number of
 * queries — and changes no row of either; then the owner's own call passes, and a write of his does change his rows,
 * so the comparison would have seen a foreign one. A first call, not counted, reads the caller's standing at the access
 * gate, which is then kept.
 *
 * @param  Closure(string): array{0: string, 1: string, 2?: array<string, mixed>}  $call  method, address and body for an id
 */
function idorForeignLikeUnknown(User $owner, User $other, string $id, Closure $call, int $answered): void
{
    $rows = fn (): array => [idorRowsOf($owner), idorRowsOf($other)];
    $before = $rows();
    idorAs($other);
    test()->json(...$call(IDOR_UNKNOWN_ULID))->assertNotFound();

    [$foreign, $foreignQueries] = idorCounted(fn (): TestResponse => test()->json(...$call($id)));
    [$unknown, $unknownQueries] = idorCounted(fn (): TestResponse => test()->json(...$call(IDOR_UNKNOWN_ULID)));

    $foreign->assertNotFound()->assertJsonPath('code', 'not_found');
    expect($foreign->getContent())->toBe($unknown->getContent())
        ->and($foreignQueries)->toBe($unknownQueries)->toBeGreaterThan(0)
        ->and($rows())->toBe($before);

    idorAs($owner);
    $own = $call($id);
    test()->json(...$own)->assertStatus($answered);

    if ($own[0] === 'GET') {
        expect($rows())->toBe($before);
    } else {
        expect(idorRowsOf($owner))->not->toBe($before[0]);
    }
}

function idorAs(User $user): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
}

/**
 * Every personal row of the user, as the matrix compares them before and after another user's call — without the
 * listing's channel and post, which `ResolveListingRef` back-fills into every row of a number that lacks them (public
 * data of the listing, not the user's).
 *
 * @return array<string, list<array<string, mixed>>>
 */
function idorRowsOf(User $user): array
{
    $rows = [];

    foreach (['favorites', 'listing_views', 'hidden_listings', 'blocked_authors', 'listing_votes', 'found_answers', 'user_settings', 'radars', 'user_action_log', 'owner_listings', 'owner_waitlist', 'bot_listing_messages'] as $table) {
        $rows[$table] = array_map(
            fn (object $row): array => array_diff_key((array) $row, ['source_channel' => true, 'source_post_id' => true]),
            DB::table($table)->where('user_id', $user->id)->orderBy(in_array($table, ['user_settings', 'owner_waitlist'], true) ? 'user_id' : 'id')->get()->all(),
        );
    }

    $photos = DB::table('owner_listing_photos')->whereIn('owner_listing_id', array_column($rows['owner_listings'], 'id'));
    $requests = DB::table('contact_requests')->where(fn (Builder $query): Builder => $query->where('owner_id', $user->id)->orWhere('seeker_id', $user->id));

    return [
        ...$rows,
        'owner_listing_photos' => array_map(fn (object $row): array => (array) $row, $photos->orderBy('id')->get()->all()),
        'contact_requests' => array_map(fn (object $row): array => (array) $row, $requests->orderBy('id')->get()->all()),
    ];
}

/**
 * The response of the call and the number of queries it sent.
 *
 * @param  Closure(): TestResponse  $call
 * @return array{0: TestResponse, 1: int}
 */
function idorCounted(Closure $call): array
{
    $queries = new ArrayObject;
    DB::listen(function (QueryExecuted $query) use ($queries): void {
        $queries[] = $query->sql;
    });
    $before = count($queries);
    $response = $call();

    return [$response, count($queries) - $before];
}

/**
 * A listing read for everyone (feed, count, new, flow, map): the owner's favourite, hide and block change the other
 * user's answer in nothing.
 */
function idorListingRead(string $uri, User $owner, User $other): void
{
    idorAs($other);
    $before = test()->getJson($uri)->assertOk()->json();
    idorAs($owner);
    test()->getJson($uri)->assertOk();
    Favorite::factory()->for($owner)->create(['listing_number' => 100012]);
    HiddenListing::factory()->for($owner)->create(['listing_number' => 100013]);
    BlockedAuthor::factory()->for($owner)->create(['author_key' => IDOR_AUTHOR, 'kind' => 'source', 'label' => '@idor_channel']);
    idorAs($other);

    expect(test()->getJson($uri)->assertOk()->json())->toBe($before);
}

/** A card action (contact, translation): answered for either user alike, and `404` for an unknown number. */
function idorCardAction(string $action, User $owner, User $other): void
{
    $headers = ['Accept-Language' => 'uz'];
    idorAs($owner);
    test()->postJson("/api/v1/listings/100012/{$action}", [], $headers)->assertOk();
    idorAs($other);
    test()->postJson("/api/v1/listings/100012/{$action}", [], $headers)->assertOk();
    test()->postJson("/api/v1/listings/999404/{$action}", [], $headers)->assertNotFound()->assertJsonPath('code', 'not_found');
}

it('has a row for every bearer route, and none for a route that is gone', function (): void {
    $routes = array_keys(idorBearerRoutes());
    $rows = array_keys(idorMatrix());
    sort($rows);

    expect(array_values(array_diff($routes, $rows)))->toBe([])
        ->and(array_values(array_diff($rows, $routes)))->toBe([])
        ->and($routes)->toHaveCount(61);
});

it('fails the coverage on a bearer route registered without a row, however its Sanctum guard is declared', function (string $middleware): void {
    Router::middleware(['api', $middleware])->get('api/v1/idor-probe', fn (): string => 'probe')->name('api.v1.idor-probe');
    Router::getRoutes()->refreshNameLookups();

    expect(array_values(array_diff(array_keys(idorBearerRoutes()), array_keys(idorMatrix()))))->toBe(['api.v1.idor-probe']);

    test()->getJson('/api/v1/idor-probe')->assertUnauthorized();
})->with([
    'auth:sanctum' => 'auth:sanctum',
    'Sanctum and a second guard' => 'auth:sanctum,web',
    'a second guard first' => 'auth:web,sanctum',
    'the class name' => Authenticate::class.':sanctum',
    'Authenticate::using()' => Authenticate::using('web', 'sanctum'),
]);

it('counts no route as a bearer route whose guards leave Sanctum out', function (string $middleware): void {
    Router::middleware(['api', $middleware])->get('api/v1/idor-probe', fn (): string => 'probe')->name('api.v1.idor-probe');
    Router::getRoutes()->refreshNameLookups();

    expect(idorBearerRoutes())->not->toHaveKey('api.v1.idor-probe');
})->with(['auth:web', 'a guard named like it' => 'auth:sanctum-like']);

it('counts the rows run here and those covered by the media and intake tests', function (): void {
    $kinds = array_count_values(array_column(idorMatrix(), 0));
    ksort($kinds);

    expect($kinds)->toBe(['intake' => 2, 'media' => 5, 'real' => 54]);
});

it('points every media and intake row at an ownership test that exists', function (string $name): void {
    [$kind, $test] = idorMatrix()[$name];
    $file = $kind === 'intake' ? 'Intake/IntakeAccessTest.php' : 'Media/MediaOwnershipTest.php';
    $source = (string) file_get_contents(base_path('tests/Feature/'.$file));

    expect(is_string($test) && str_contains($source, "it('{$test}'"))->toBeTrue("{$name} points at a missing test.");
})->with(fn (): array => array_keys(array_filter(idorMatrix(), fn (array $row): bool => $row[0] !== 'real')));

it('answers 401 without a token on every row', function (string $name): void {
    [$method, $uri] = idorBearerRoutes()[$name];

    test()->json($method, $uri)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
})->with(fn (): array => array_keys(idorMatrix()));

it('answers a blocked user 403 blocked on every user row and stores nothing for him', function (string $name): void {
    [$method, $uri] = idorBearerRoutes()[$name];
    $blocked = User::factory()->telegram()->create();
    AccessGrant::factory()->for($blocked)->blocked()->create();
    Sanctum::actingAs($blocked, ['app:read', 'app:write', 'media:write']);

    test()->json($method, $uri)->assertForbidden()->assertJsonPath('code', 'access_denied')->assertJsonPath('reason', 'blocked');

    expect(array_filter(idorRowsOf($blocked)))->toBe([]);
})->with(fn (): array => array_keys(array_filter(idorMatrix(), fn (array $row): bool => $row[0] !== 'intake')));

it('holds for the owner, another user and an unknown id on every real row', function (string $name): void {
    [$kind, $row] = idorMatrix()[$name];
    [$owner, $other] = User::factory()->count(2)->create()->all();

    expect($kind)->toBe('real');

    if ($row instanceof Closure) {
        $row($owner, $other);
    }
})->with(fn (): array => array_keys([...idorRealRows(), ...idorOwnerRows()]));
