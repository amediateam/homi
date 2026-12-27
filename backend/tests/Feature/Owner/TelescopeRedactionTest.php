<?php

use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Owner\OwnerPhone;
use App\Services\Owner\PersonalWrites;
use App\Services\Owner\PhoneWindow;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\JobWatcher;
use Laravel\Telescope\Watchers\ModelWatcher;
use Laravel\Telescope\Watchers\QueryWatcher;
use Laravel\Telescope\Watchers\RequestWatcher;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84, "Leak protections": Telescope keeps no entry of the owner cabinet, whatever `telescope.record_all` says —
 * its requests, the contact methods' requests, the jobs of `App\Jobs\Owner` and `App\Jobs\Requests`, the queries that
 * name a cabinet table and the model entries of an owner listing or a contact request, failed ones included.
 */

/** Whether every Telescope filter keeps the entry. */
function cabinetTelescopeKeeps(IncomingEntry $entry): bool
{
    return collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry));
}

/** @param  array<string, mixed>  $content */
function telescopeEntry(string $type, array $content): IncomingEntry
{
    return IncomingEntry::make($content)->type($type);
}

beforeEach(function (): void {
    config(['telescope.record_all' => true]);
});

it('keeps no request of the owner cabinet or of a contact method, by its path or its controller, failed ones included', function (string $uri, ?string $action, int $status): void {
    expect(cabinetTelescopeKeeps(telescopeEntry(EntryType::REQUEST, ['uri' => $uri, 'controller_action' => $action, 'response_status' => $status])))->toBeFalse();
})->with([
    'list' => ['/api/v1/owner/listings', 'App\Http\Controllers\Api\V1\Owner\OwnerListingController@index', 200],
    'show' => ['/api/v1/owner/listings/01JH0000000000000000000000', 'App\Http\Controllers\Api\V1\Owner\OwnerListingController@show', 404],
    'update failed' => ['/api/v1/owner/listings/01JH0000000000000000000000', null, 500],
    'place with a point' => ['/api/v1/owner/place?lat=41.31108&lon=69.27974', null, 200],
    'doubled slash and case' => ['//API/v1//Owner/listings', null, 200],
    'encoded slash' => ['/api/v1/owner%2Flistings', null, 422],
    'contact' => ['/api/v1/listings/100001/contact', 'App\Http\Controllers\Api\V1\Listings\ListingContactController', 200],
    'contact request' => ['/api/v1/listings/10000001/contact-request', 'App\Http\Controllers\Api\V1\Listings\ListingContactRequestController', 201],
    'owner controller elsewhere' => ['/somewhere', 'App\Http\Controllers\Api\V1\Owner\OwnerPlaceController', 200],
]);

it('still keeps the other requests', function (string $uri, ?string $action): void {
    expect(cabinetTelescopeKeeps(telescopeEntry(EntryType::REQUEST, ['uri' => $uri, 'controller_action' => $action, 'response_status' => 200])))->toBeTrue();
})->with([
    ['/api/v1/listings/100001', 'App\Http\Controllers\Api\V1\Listings\ListingController@show'],
    ['/api/v1/listings/100001/translation', null],
    ['/api/v1/ownerx', null],
    ['/api/v1/me', 'App\Http\Controllers\Api\V1\MeController'],
]);

it('keeps no command of the operators, whose reason is typed by hand, and keeps the other commands', function (): void {
    expect(cabinetTelescopeKeeps(telescopeEntry(EntryType::COMMAND, ['command' => 'owner:withdraw', 'arguments' => ['listing' => '10000001'], 'options' => ['reason' => '+998 90 123 45 67']])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::COMMAND, ['command' => 'owner:deny-phone'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::COMMAND, ['command' => 'radars:poll'])))->toBeTrue()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::COMMAND, ['command' => 'user:finder'])))->toBeTrue();
});

it('keeps no command that shows or changes what an operator sees of an owner or a user', function (string $command): void {
    expect(Artisan::all())->toHaveKey($command)
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::COMMAND, ['command' => $command, 'arguments' => ['reference' => '10000001']])))->toBeFalse();
})->with(['owner:allow-phone', 'owner:deny-phone', 'owner:holds', 'owner:show', 'user:find', 'reports:list', 'intake:channel']);

it('keeps no job of the cabinet, contact requests or channel listings, and keeps the other jobs', function (): void {
    expect(cabinetTelescopeKeeps(telescopeEntry(EntryType::JOB, ['name' => 'App\Jobs\Owner\WritePublicPhotos', 'status' => 'failed'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::JOB, ['name' => 'App\Jobs\Requests\ExpireRequests', 'status' => 'pending'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::JOB, ['name' => 'App\Jobs\Intake\ProcessIntakeEvent', 'status' => 'failed'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::JOB, ['name' => 'App\Jobs\Matching\MatchChannelListing', 'status' => 'pending'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::JOB, ['name' => 'App\Jobs\Photos\FetchChannelPhoto', 'status' => 'processed'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::JOB, ['name' => 'App\Jobs\Media\ConvertMedia', 'status' => 'processed'])))->toBeTrue();
});

it('keeps no query that names a cabinet table, and keeps the others', function (): void {
    expect(cabinetTelescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'update "owner_listings" set "landmark" = \'near the bazaar\' where "id" = \'01JH\''])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'select * from owner_check_results'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'select * from "contact_requests" where "id" = 1'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'select "city_code" from "geo_boundaries" where ST_Covers(geom, ST_SetSRID(ST_MakePoint(69.2401, 41.2995), 4326))'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'select * from "owner_listing_photos"'])))->toBeTrue()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'select * from "users" where "id" = 1'])))->toBeTrue();
});

it('keeps no model entry of sensitive owner or channel records, and keeps the others', function (): void {
    expect(cabinetTelescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\OwnerListing:01JH0000000000000000000000', 'action' => 'updated'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\ContactRequest:01JH0000000000000000000000', 'action' => 'created'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\OwnerPhoneDenial:phone:0123456789abcdef0123456789abcdef', 'action' => 'created'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\ChannelListing:01JH0000000000000000000000', 'action' => 'updated'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\ChannelListingPhoto:01JH0000000000000000000000', 'action' => 'created'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\ListingRef:1', 'action' => 'updated'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\IntakeEvent:01JH0000000000000000000000', 'action' => 'created'])))->toBeFalse()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\OwnerListingPhoto:01JH0000000000000000000000', 'action' => 'created'])))->toBeTrue()
        ->and(cabinetTelescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\User:1', 'action' => 'updated'])))->toBeTrue();
});

it('hides the number, the point and the request texts in the payload of every other request outside local', function (): void {
    expect(Telescope::$hiddenRequestParameters)->toContain('phone', 'lat', 'lon', 'message', 'move_in', 'init_data', 'initData');
});

it('stores no entry of the cabinet or its jobs, no digit of the number and none of the true point when Telescope records everything', function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config(['telescope.record_all' => true, 'media.disks.private' => 'local', 'media.disks.public' => 'public', 'contacts.author_key_secret' => str_repeat('k', 32)]);
    $user = User::factory()->create(['telegram_user_id' => 700300400]);
    UserSetting::factory()->for($user)->create(['city' => 'tashkent']);
    $active = OwnerListing::factory()->for($user)->filled()->active()->create();
    $draft = OwnerListing::factory()->for($user)->filled()->create();
    Storage::disk('local')->put('originals/telescope.jpg', OwnerPhotoBytes::jpeg());
    OwnerListingPhoto::factory()->for($draft, 'listing')->create(['position' => 1, 'original_path' => 'originals/telescope.jpg']);
    Sanctum::actingAs($user, ['app:read', 'app:write']);

    foreach ([new RequestWatcher(['size_limit' => 64]), new QueryWatcher(['slow' => 0]), new ModelWatcher(['events' => ['eloquent.*']]), new JobWatcher] as $watcher) {
        $watcher->register(app());
    }

    Telescope::startRecording(loadMonitoredTags: false);

    try {
        $id = (string) $this->postJson('/api/v1/owner/listings')->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/owner/listings/{$id}", ['lat' => 41.28777, 'lon' => 69.20111, 'landmark' => 'HOMI-LANDMARK'])->assertOk();
        $this->post("/api/v1/owner/listings/{$active->id}/photos", ['file' => UploadedFile::fake()->createWithContent('p.jpg', OwnerPhotoBytes::jpeg())], ['Accept' => 'application/json'])->assertCreated();
        $this->getJson("/api/v1/owner/listings/{$id}")->assertOk();
        $this->postJson("/api/v1/owner/listings/{$draft->id}/phone-request")->assertOk();
        expect(app(PhoneWindow::class)->accept(700300400, 700300400, OwnerPhone::fromContact('+998 93 846 27 15') ?? throw new LogicException)?->id)->toBe($draft->id);
        $this->postJson("/api/v1/owner/listings/{$draft->id}/publish")->assertOk()->assertJsonPath('data.status', 'active');
        $this->getJson("/api/v1/owner/listings/{$draft->id}")->assertOk()->assertJsonPath('data.phone_set', true);
        $this->patchJson("/api/v1/owner/listings/{$draft->id}", ['lat' => 41.28444, 'lon' => 69.20222])->assertOk();
        $this->getJson('/api/v1/owner/listings')->assertOk();
        $this->getJson('/api/v1/owner/place?lat=41.28777&lon=69.20111')->assertOk();
        $this->getJson('/api/v1/me')->assertOk();

        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
    }

    $entries = DB::table('telescope_entries')->get(['type', 'content']);
    $text = str_replace('\\/', '/', $entries->pluck('content')->implode("\n"));
    $joined = (string) preg_replace('/(?<=\d)[\s\-().]+(?=\d)/', '', $text);
    $requests = $entries->where('type', 'request')->map(fn (object $entry): mixed => json_decode($entry->content, true)['uri'] ?? null)->values()->all();

    expect($requests)->toBe(['/api/v1/me'])
        ->and($entries->where('type', 'query')->count())->toBeGreaterThan(0)
        ->and(Storage::disk('public')->allFiles("owner/{$draft->fresh()?->photo_token}"))->toHaveCount(2)
        ->and($text)->not->toContain('41.28777')->not->toContain('69.20111')->not->toContain('HOMI-LANDMARK')
        ->not->toContain('41.28444')->not->toContain('69.20222')->not->toContain('41.28512')->not->toContain('69.20345')->toContain('/api/v1/me')->not->toContain('/api/v1/owner/')
        ->and($joined)->not->toContain('8462715')->not->toContain('938462715')
        ->and($text)
        ->not->toContain('App\\\\Models\\\\OwnerListing:')->not->toContain('App\\\\Jobs\\\\Owner');

    foreach ($entries->where('type', 'query') as $entry) {
        expect(PersonalWrites::names((string) (json_decode($entry->content, true)['sql'] ?? '')))->toBeFalse();
    }
});
