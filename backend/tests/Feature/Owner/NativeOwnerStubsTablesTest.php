<?php

use App\Models\OwnerListing;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84 part A moved the stub bodies of nine owner methods to `NativeOwnerStubs` (WP-40's rule): while
 * `sources.native_stubs` is on, as in the end-to-end suite, they answer the scenarios of `StubOwner` and no query
 * touches the cabinet's tables, whatever native rows exist.
 */

const CABINET_TABLES = ['owner_listings', 'owner_listing_photos', 'owner_listing_opens', 'geo_boundaries'];

beforeEach(function (): void {
    config(['sources.native_stubs' => true]);
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
    OwnerListing::factory()->for($this->user)->filled()->active()->create();
});

it('sends no query to a cabinet table and answers the stub', function (string $method, string $uri, array $body, int $status): void {
    $before = OwnerListing::query()->count();
    $statements = new ArrayObject;
    DB::listen(function (QueryExecuted $query) use ($statements): void {
        $statements[] = $query->sql;
    });

    $response = $method === 'UPLOAD'
        ? $this->post($uri, ['file' => UploadedFile::fake()->createWithContent('p.jpg', OwnerPhotoBytes::jpeg())], ['Accept' => 'application/json'])
        : $this->json($method, $uri, $body);
    $response->assertStatus($status);

    $touching = array_values(array_filter(
        $statements->getArrayCopy(),
        fn (string $sql): bool => preg_match('/\b(?:'.implode('|', CABINET_TABLES).')\b/', $sql) === 1,
    ));

    expect($touching)->toBe([])->and(OwnerListing::query()->count())->toBe($before);

    if (in_array($status, [200, 201], true)) {
        $response->assertJsonPath('meta.source', 'stub');
    }
})->with([
    'list' => ['GET', '/api/v1/owner/listings', [], 200],
    'new draft' => ['POST', '/api/v1/owner/listings', [], 200],
    'show' => ['GET', '/api/v1/owner/listings/01JF0000000000000000000001', [], 200],
    'update' => ['PATCH', '/api/v1/owner/listings/01JF0000000000000000000001', ['rooms' => 2], 200],
    'destroy' => ['DELETE', '/api/v1/owner/listings/01JF0000000000000000000001', [], 204],
    'photo upload' => ['UPLOAD', '/api/v1/owner/listings/01JF0000000000000000000001/photos', [], 201],
    'photo order' => ['PUT', '/api/v1/owner/listings/01JF0000000000000000000001/photos/order', ['ids' => []], 422],
    'place' => ['GET', '/api/v1/owner/place?lat=41.28&lon=69.2', [], 200],
]);
