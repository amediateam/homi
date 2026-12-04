<?php

use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84 (SEC-REQ-014): every owner method with another user's `{id}`, or with the caller's listing and another
 * listing's `{photo}`, answers `404 not_found` and changes nothing. The methods still on stubs in part A (publish,
 * status, contact mode, phone request, requests) know no native id and answer `404` as well.
 */

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config(['media.disks.private' => 'local', 'media.disks.public' => 'public']);
    $this->victim = User::factory()->create();
    $this->listing = OwnerListing::factory()->for($this->victim)->filled()->create(['description' => 'Чужой текст']);
    $this->photo = OwnerListingPhoto::factory()->for($this->listing, 'listing')->create(['position' => 1]);
    $this->attacker = User::factory()->create();
    $this->own = OwnerListing::factory()->for($this->attacker)->create();
    Sanctum::actingAs($this->attacker, ['app:read', 'app:write']);
});

/** @return array<string, mixed> every column of the victim's listing and photo */
function victimState(OwnerListing $listing): array
{
    return [
        'listing' => OwnerListing::query()->find($listing->id)?->getAttributes(),
        'photos' => OwnerListingPhoto::query()->where('owner_listing_id', $listing->id)->orderBy('position')->get()->map->getAttributes()->all(),
    ];
}

it('answers 404 for another user\'s listing and changes nothing', function (string $method, string $path, array $body): void {
    $before = victimState($this->listing);
    $names = ['{id}' => $this->listing->id, '{photo}' => $this->photo->id];
    $uri = '/api/v1/owner/listings/'.strtr($path, $names);
    $body = array_map(fn (mixed $value): mixed => is_array($value) ? array_map(fn (string $item): string => strtr($item, $names), $value) : $value, $body);

    $this->json($method, $uri, $body)->assertNotFound()->assertJsonPath('code', 'not_found');

    expect(victimState($this->listing))->toBe($before);
})->with([
    'show' => ['GET', '{id}', []],
    'update' => ['PATCH', '{id}', ['description' => 'Взлом', 'rooms' => 1]],
    'destroy' => ['DELETE', '{id}', []],
    'photo destroy' => ['DELETE', '{id}/photos/{photo}', []],
    'photo order' => ['PUT', '{id}/photos/order', ['ids' => ['{photo}']]],
    'contact mode' => ['PUT', '{id}/contact-mode', ['mode' => 'phone']],
    'phone request' => ['POST', '{id}/phone-request', []],
    'publish' => ['POST', '{id}/publish', []],
    'status' => ['PUT', '{id}/status', ['status' => 'paused']],
    'requests' => ['GET', '{id}/requests', []],
]);

it('answers 404 for a photo upload to another user\'s listing and stores nothing', function (): void {
    $this->post("/api/v1/owner/listings/{$this->listing->id}/photos", ['file' => UploadedFile::fake()->createWithContent('p.jpg', OwnerPhotoBytes::jpeg())], ['Accept' => 'application/json'])
        ->assertNotFound();

    expect($this->listing->photos()->count())->toBe(1)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('answers 404 for another listing\'s photo under the caller\'s own listing', function (): void {
    $before = victimState($this->listing);

    $this->deleteJson("/api/v1/owner/listings/{$this->own->id}/photos/{$this->photo->id}")->assertNotFound();

    expect(victimState($this->listing))->toBe($before);
});

it('never lists another user\'s listing', function (): void {
    expect($this->getJson('/api/v1/owner/listings')->assertOk()->json('data.items.*.id'))->toBe([$this->own->id]);
});
