<?php

use App\Enums\ContactMode;
use App\Enums\OwnerListingStatus;
use App\Models\HarvestedMedian;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Owner\PublicPhotoWriter;
use App\Services\Sources\Data\ListingDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\NativeListings;

/*
 * WP-86, test 10: the card, the preview and the map point of a native listing — in ru, uz and en and in USD and UZS,
 * the owner's number masked in every text and never in the author, the public photo copies without the listing
 * number, the comparison with a district, a city or no median, the unlisted card of a paused, rented or removed
 * listing, one `404` for a held, withdrawn, purged or unknown one, and no key holding the true point.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000, 'media.public_url' => 'https://cdn.homi.test']);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    NativeListings::onLegacy();
});

function nativeCard(int $number, string $locale = 'ru', string $currency = 'USD'): ListingDetails
{
    $context = NativeListings::context($locale, $currency);

    return NativeListings::source('card', $context)->details($number, $context);
}

/** Two photos with their public copies under a token. */
function nativeWithPhotos(OwnerListing $listing): OwnerListing
{
    foreach ([1, 2] as $position) {
        OwnerListingPhoto::factory()->for($listing, 'listing')->create(['position' => $position]);
    }

    $listing->refresh();
    $listing->forceFill(['photo_token' => '01234567890123456789', 'photo_set' => PublicPhotoWriter::signature($listing->photos)])->save();

    return $listing;
}

it('presents the card in each locale and currency', function (string $locale, string $currency, string $title, string $display, ?string $alt, string $period, string $when, string $author): void {
    NativeListings::publish(['number' => 10000301, 'published_at' => now()->subDays(3)]);

    $card = nativeCard(10000301, $locale, $currency);

    expect($card->preview->title)->toBe($title)
        ->and($card->preview->price?->display)->toBe($display)
        ->and($card->preview->price?->alt)->toBe($alt)
        ->and($card->preview->price?->period)->toBe($period)
        ->and($card->preview->price?->usd)->toBe(450)
        ->and($card->preview->postedWhen)->toBe($when)
        ->and($card->preview->postedAt)->toBe(now()->subDays(3)->toIso8601String())
        ->and($card->authorKind)->toBe('phone')
        ->and($card->authorLabel)->toBe($author)
        ->and($card->authorCount)->toBe(1)
        ->and($card->preview->isOwner)->toBeTrue()
        ->and($card->preview->ownerVerified)->toBeTrue()
        ->and($card->preview->ownerSelf)->toBeTrue()
        ->and($card->owner->tier?->value)->toBe('self')
        ->and($card->geoRadiusM)->toBe(500)
        ->and($card->priceHistory)->toHaveCount(1)
        ->and($card->sources)->toBe([])
        ->and($card->publications)->toBe(1)
        ->and($card->channels)->toBe(0)
        ->and($card->daysListed)->toBe(3);
})->with([
    'ru USD' => ['ru', 'USD', '2-комн. квартира, 54,5 м²', '$450', '≈ 5,8 млн сум', '/мес', '3 дня назад', 'Хозяин'],
    'ru UZS' => ['ru', 'UZS', '2-комн. квартира, 54,5 м²', '5 760 000 сум', '≈ $450', '/мес', '3 дня назад', 'Хозяин'],
    'uz USD' => ['uz', 'USD', '2 xonali kvartira, 54,5 m²', '$450', '≈ 5,8 mln soʻm', '/oy', '3 kun oldin', 'Uy egasi'],
    'uz UZS' => ['uz', 'UZS', '2 xonali kvartira, 54,5 m²', '5 760 000 soʻm', '≈ $450', '/oy', '3 kun oldin', 'Uy egasi'],
    'en USD' => ['en', 'USD', '2-room apartment, 54.5 m²', '$450', '≈ 5.8M UZS', '/mo', '3 days ago', 'Owner'],
    'en UZS' => ['en', 'UZS', '2-room apartment, 54.5 m²', '5,760,000 UZS', '≈ $450', '/mo', '3 days ago', 'Owner'],
]);

it('shows the owner\'s own sum of a listing priced in UZS', function (): void {
    NativeListings::publish(['number' => 10000301, 'price' => 7_000_000, 'currency' => 'UZS', 'price_usd' => 547]);

    expect(nativeCard(10000301, 'ru', 'UZS')->preview->price?->display)->toBe('7 000 000 сум')
        ->and(nativeCard(10000301, 'ru', 'USD')->preview->price?->display)->toBe('$547')
        ->and(nativeCard(10000301, 'ru', 'USD')->preview->price?->alt)->toBe('≈ 7,0 млн сум');
});

it('writes an area with at most one decimal, rounded first', function (string $area, string $title): void {
    NativeListings::publish(['number' => 10000305, 'rooms' => 2, 'area_m2' => $area]);

    expect(nativeCard(10000305)->preview->title)->toBe($title);
})->with([
    'just below a whole' => ['54.96', '2-комн. квартира, 55 м²'],
    'one decimal' => ['54.5', '2-комн. квартира, 54,5 м²'],
    'two decimals' => ['54.44', '2-комн. квартира, 54,4 м²'],
]);

it('names a room, a five-room flat and the facts', function (): void {
    NativeListings::publish(['number' => 10000301, 'room' => true, 'rooms' => null, 'area_m2' => '18']);
    NativeListings::publish(['number' => 10000302, 'rooms' => 5, 'area_m2' => '120', 'tenants' => ['family', 'girls'], 'pets' => true]);

    $room = nativeCard(10000301);
    $five = nativeCard(10000302);

    expect($room->preview->title)->toBe('1-комн. комната, 18 м²')
        ->and($room->preview->type?->value)->toBe('room')
        ->and($room->preview->rooms)->toBe(1)
        ->and($five->preview->title)->toBe('5+-комн. квартира, 120 м²')
        ->and(array_map(fn ($fact): array => [$fact->key, $fact->label, $fact->value], $five->facts))->toBe([
            ['rooms', 'Комнат', '5'],
            ['area', 'Площадь', '120 м²'],
            ['floor', 'Этаж', '3 из 9'],
            ['renovation', 'Ремонт', 'Евроремонт'],
            ['furniture', 'Мебель', 'Есть'],
            ['tenants', 'Кому сдаётся', 'Семье, Девушкам'],
            ['pets', 'Животные', 'Можно'],
        ]);
});

it('masks the owner\'s number in the description and the landmark, and never shows a digit of it elsewhere', function (): void {
    $listing = OwnerListing::factory()->active()->withPhone('+998901234567')->create([
        'number' => 10000301,
        'description' => 'Звоните +998 90 123 45 67 после 18:00.',
        'landmark' => 'у метро, тел 901234567',
        'contact_mode' => ContactMode::Phone,
    ]);

    $card = nativeCard($listing->number);
    $json = json_encode([$card->preview->toArray(), $card->owner->description, $card->authorLabel], JSON_UNESCAPED_UNICODE);

    expect($card->owner->description)->not->toContain('123 45 67')
        ->and($card->preview->landmark)->not->toContain('901234567')
        ->and($json)->not->toMatch('/1234567|123\D?45\D?67/')
        ->and($card->authorLabel)->toBe('Хозяин')
        ->and($card->hasPhone)->toBeTrue()
        ->and($card->contactMode)->toBe(ContactMode::Phone);
});

it('gives the public photo copies without the listing number, in the form the client derives the small copy from', function (): void {
    $listing = nativeWithPhotos(NativeListings::publish(['number' => 10000301]));

    $card = nativeCard($listing->number);

    expect($card->photoItems)->toHaveCount(2)
        ->and($card->preview->photosPreview)->toHaveCount(2)
        ->and($card->preview->photosCount)->toBe(2)
        ->and($card->preview->photosCover)->toBeNull();

    foreach ($card->photoItems as $i => $url) {
        expect($url)->toStartWith('https://cdn.homi.test/owner/01234567890123456789/'.($i + 1).'.jpg?v=')
            ->and($url)->not->toContain('10000301')
            ->and(preg_match('/^([^?#]*\/\d+\/\d+)\.jpg\?/', $url))->toBe(1);
    }
});

it('names no photo while the copies do not show the current photos', function (): void {
    $listing = nativeWithPhotos(NativeListings::publish(['number' => 10000301]));
    $listing->forceFill(['photo_set' => 'stale'])->save();

    expect(nativeCard($listing->number)->photoItems)->toBe([]);
});

it('compares with the district median, else the city median, else not at all', function (?string $district, ?string $scope, ?string $name): void {
    if ($district !== null) {
        HarvestedMedian::factory()->create(['district_code' => $district, 'value_usd' => 500]);
    }

    NativeListings::publish(['number' => 10000301]);

    $card = nativeCard(10000301);

    if ($scope === null) {
        expect($card->comparison)->toBeNull()
            ->and($card->preview->medianDelta)->toBeNull()
            ->and($card->preview->marketTone)->toBeNull();

        return;
    }

    expect($card->comparison?->scope)->toBe($scope)
        ->and($card->comparison?->value)->toEqual(500)
        ->and($card->comparison?->own)->toEqual(450)
        ->and($card->comparison?->district)->toBe($name)
        ->and($card->preview->medianDelta)->toBe(-0.1)
        ->and($card->preview->marketTone)->toBe('good')
        ->and($card->preview->marketLabel)->toBeNull()
        ->and($card->marketCode)->toBeNull();
})->with([
    'the district' => ['chilonzor', 'district', 'Чиланзар'],
    'the city' => ['', 'city', null],
    'none' => [null, null, null],
]);

it('compares a room with no median: not on the card, the preview or the map point', function (): void {
    HarvestedMedian::factory()->create(['rooms' => 1, 'value_usd' => 500]);
    NativeListings::publish(['number' => 10000301, 'room' => true, 'rooms' => null, 'price' => 200, 'price_usd' => 200]);
    $context = NativeListings::context();

    $card = nativeCard(10000301);
    $points = app(NativeListingSource::class)->points(NativeListings::filters(['types' => ['room']]), $context);

    expect($card->comparison)->toBeNull()
        ->and($card->preview->medianDelta)->toBeNull()
        ->and($card->preview->marketTone)->toBeNull()
        ->and($points)->toHaveCount(1)
        ->and($points[0]->tone)->toBeNull();
});

it('answers the unlisted card of a listing out of the feed', function (array $columns): void {
    $listing = nativeWithPhotos(OwnerListing::factory()->active()->withPhone()->create(['number' => 10000301, 'contact_mode' => ContactMode::Phone, 'pets' => true, ...$columns]));
    HarvestedMedian::factory()->create(['value_usd' => 500]);

    $card = nativeCard($listing->number);

    expect($card->preview->statusText)->toBe('Снято с публикации')
        ->and($card->preview->title)->toBe('2-комн. квартира, 54,5 м²')
        ->and($card->preview->price?->display)->toBe('$450')
        ->and($card->preview->deal?->value)->toBe('rent_long')
        ->and($card->preview->districtName)->toBe('Чиланзар')
        ->and($card->preview->landmark)->toBeNull()
        ->and($card->preview->location)->toBeNull()
        ->and($card->preview->centerKm)->toBeNull()
        ->and($card->owner->description)->toBeNull()
        ->and($card->facts)->toBe([])
        ->and($card->photoItems)->toBe([])
        ->and($card->preview->photosPreview)->toBe([])
        ->and($card->hasPhone)->toBeFalse()
        ->and([$card->preview->floor, $card->preview->floorsTotal, $card->preview->petsOk])->toBe([null, null, false])
        ->and([$card->priceHistory, $card->views, $card->authorCount, $card->contactMode])->toBe([[], 0, 0, null])
        ->and([$card->geoRadiusM, $card->comparison, $card->owner->responseMinutes])->toBe([null, null, null])
        ->and([$card->preview->medianDelta, $card->preview->marketTone])->toBe([null, null])
        ->and([$card->preview->postedWhen, $card->preview->postedAt, $card->daysListed])->toBe(['', null, 0]);
})->with([
    'paused' => [['status' => OwnerListingStatus::Paused]],
    'rented' => [['status' => OwnerListingStatus::Rented]],
    'removed' => [['status' => OwnerListingStatus::Removed]],
]);

it('answers one 404 not_found for a held, withdrawn, purged, draft, never published or unknown native number, and meta.source native for a card', function (): void {
    $user = User::factory()->create();
    NativeListings::publish(['number' => 10000301]);
    NativeListings::publish(['number' => 10000302, 'purged_at' => now()]);
    OwnerListing::factory()->filled()->create(['number' => 10000303, 'status' => OwnerListingStatus::Draft]);
    OwnerListing::factory()->active()->create(['number' => 10000304, 'status' => OwnerListingStatus::Paused, 'held_at' => now(), 'published_at' => null]);
    NativeListings::publish(['number' => 10000305, 'held_at' => now()]);
    NativeListings::publish(['number' => 10000306, 'withdrawn_at' => now()]);
    Sanctum::actingAs($user, ['app:read']);

    $this->getJson('/api/v1/listings/10000301')->assertOk()->assertJsonPath('meta.source', 'native')->assertJsonPath('data.origin', 'native');
    $this->getJson('/api/v1/listings/10000301?preview=1')->assertOk()->assertJsonPath('meta.source', 'native');

    $one = ['success' => false, 'message' => 'Listing not found.', 'code' => 'not_found'];

    foreach ([10000302, 10000303, 10000304, 10000305, 10000306, 10000399] as $number) {
        $this->getJson("/api/v1/listings/{$number}")->assertNotFound()->assertExactJson($one);
        $this->getJson("/api/v1/listings/{$number}?preview=1")->assertNotFound()->assertExactJson($one);
    }
});

it('never holds the true point in the card, the preview or the map point', function (): void {
    NativeListings::publish(['number' => 10000301]);
    Sanctum::actingAs(User::factory()->create(), ['app:read']);

    $answers = [
        $this->getJson('/api/v1/listings/10000301')->assertOk()->getContent(),
        $this->getJson('/api/v1/listings/10000301?preview=1')->assertOk()->getContent(),
        json_encode(NativeListings::source('map')->map(NativeListings::filters(), NativeListings::context())->points),
    ];

    foreach ($answers as $answer) {
        expect($answer)->not->toContain('41.28512')->not->toContain('69.20345');
    }

    expect($answers[0])->toContain('41.28712')->toContain('69.20545');
});

it('presents the map point at the shown point with the price label and the tone', function (): void {
    HarvestedMedian::factory()->create(['value_usd' => 600]);
    NativeListings::publish(['number' => 10000301]);
    NativeListings::legacyFeed([]);

    $points = NativeListings::source('map')->map(NativeListings::filters(), NativeListings::context('en', 'UZS'))->points;
    $native = array_values(array_filter($points, fn ($point): bool => $point->number === 10000301));

    expect($native)->toHaveCount(1)
        ->and($native[0]->origin->value)->toBe('native')
        ->and($native[0]->lat)->toBe(41.28712)
        ->and($native[0]->label)->toBe('5,760,000 UZS')
        ->and($native[0]->tone)->toBe('good')
        ->and($native[0]->priced)->toBeTrue()
        ->and($native[0]->usd)->toBe(450);
});
