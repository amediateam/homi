<?php

use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/*
 * WP-84, "Leak protections": Telescope keeps no entry of the owner cabinet, whatever `telescope.record_all` says —
 * its requests, the contact methods' requests, the jobs of `App\Jobs\Owner` and `App\Jobs\Requests`, the queries that
 * name a cabinet table and the model entries of an owner listing or a contact request, failed ones included.
 */

/** Whether every Telescope filter keeps the entry. */
function telescopeKeeps(IncomingEntry $entry): bool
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
    expect(telescopeKeeps(telescopeEntry(EntryType::REQUEST, ['uri' => $uri, 'controller_action' => $action, 'response_status' => $status])))->toBeFalse();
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
    expect(telescopeKeeps(telescopeEntry(EntryType::REQUEST, ['uri' => $uri, 'controller_action' => $action, 'response_status' => 200])))->toBeTrue();
})->with([
    ['/api/v1/listings/100001', 'App\Http\Controllers\Api\V1\Listings\ListingController@show'],
    ['/api/v1/listings/100001/translation', null],
    ['/api/v1/ownerx', null],
    ['/api/v1/me', 'App\Http\Controllers\Api\V1\MeController'],
]);

it('keeps no job of the cabinet or of the contact requests, and keeps the other jobs', function (): void {
    expect(telescopeKeeps(telescopeEntry(EntryType::JOB, ['name' => 'App\Jobs\Owner\WritePublicPhotos', 'status' => 'failed'])))->toBeFalse()
        ->and(telescopeKeeps(telescopeEntry(EntryType::JOB, ['name' => 'App\Jobs\Requests\ExpireRequests', 'status' => 'pending'])))->toBeFalse()
        ->and(telescopeKeeps(telescopeEntry(EntryType::JOB, ['name' => 'App\Jobs\Media\ConvertMedia', 'status' => 'processed'])))->toBeTrue();
});

it('keeps no query that names a cabinet table, and keeps the others', function (): void {
    expect(telescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'update "owner_listings" set "landmark" = \'near the bazaar\' where "id" = \'01JH\''])))->toBeFalse()
        ->and(telescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'select * from owner_check_results'])))->toBeFalse()
        ->and(telescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'select * from "contact_requests" where "id" = 1'])))->toBeFalse()
        ->and(telescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'select * from "owner_listing_photos"'])))->toBeTrue()
        ->and(telescopeKeeps(telescopeEntry(EntryType::QUERY, ['sql' => 'select * from "users" where "id" = 1'])))->toBeTrue();
});

it('keeps no model entry of an owner listing or a contact request, and keeps the others', function (): void {
    expect(telescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\OwnerListing:01JH0000000000000000000000', 'action' => 'updated'])))->toBeFalse()
        ->and(telescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\ContactRequest:01JH0000000000000000000000', 'action' => 'created'])))->toBeFalse()
        ->and(telescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\OwnerListingPhoto:01JH0000000000000000000000', 'action' => 'created'])))->toBeTrue()
        ->and(telescopeKeeps(telescopeEntry(EntryType::MODEL, ['model' => 'App\Models\User:1', 'action' => 'updated'])))->toBeTrue();
});

it('hides the number, the point and the request texts in the payload of every other request outside local', function (): void {
    expect(Telescope::$hiddenRequestParameters)->toContain('phone', 'lat', 'lon', 'message', 'move_in', 'init_data', 'initData');
});
