<?php

namespace Tests\Support\Bot;

use App\Enums\Deal;
use App\Enums\ListingOrigin;
use App\Enums\SourceDriver;
use App\Enums\Telegram\DepositState;
use App\Services\Sources\Data\ListingSourceLink;
use App\Services\Sources\Data\MarketComparison;
use App\Services\Sources\Data\PriceInfo;
use App\Telegram\Rendering\ListingCardData;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use WeakReference;

/**
 * The card of `tb:619–634` (WP-53, renderer tests): every row filled, the post quoting a number masked by the source.
 * `with()` overrides fields by name.
 */
final class CardFixtures
{
    /** The masked number of the post, as `PhoneMasker` leaves it, and the synthetic number it came from. */
    public const string MASKED = '+998 ** *** ** 67';

    public const string RAW_DIGITS = '9000000067';

    /** @var list<string> the parts of the addresses the media host refuses */
    private static array $refused = [];

    /** @var WeakReference<object>|null the application whose HTTP fake answers the media host (one fake per test) */
    private static ?WeakReference $faked = null;

    /** The media host of the tests. */
    public const string MEDIA = 'https://cdn.homi.test';

    /**
     * The media host of a card test: the stub's photo addresses and the public disk on `MEDIA`, whose photos answer
     * `200 image/jpeg` with a few bytes (`Http::fake`, recorded: `Http::recorded()` lists the fetches); `$refused`
     * addresses (a part of the path) answer `404`.
     *
     * @param  list<string>  $refused
     */
    public static function media(array $refused = []): void
    {
        config(['media.public_url' => self::MEDIA, 'filesystems.disks.public.url' => self::MEDIA, 'legacy.media.public_url' => self::MEDIA.'/lm']);
        self::$refused = $refused;

        if (self::$faked?->get() === app()) {
            return;
        }

        self::$faked = WeakReference::create(app());
        Http::fake([self::MEDIA.'/*' => static function (Request $request) {
            foreach (self::$refused as $part) {
                if (str_contains($request->url(), $part)) {
                    return Http::response('', 404);
                }
            }

            return Http::response('jpeg-bytes', 200, ['Content-Type' => 'image/jpeg']);
        }]);
    }

    /**
     * The audit's comparison: the 12 nearest within 0.3 km, usually $625, this one $500.
     *
     * @param  array<string, mixed>  $with
     */
    public static function market(array $with = []): MarketComparison
    {
        return new MarketComparison(...[
            'value' => 625.0, 'own' => 500.0, 'n' => 12, 'metric' => 'month', 'scope' => 'near', 'rooms' => 2,
            'nearClass' => 'regular', 'radiusKm' => 0.3, 'district' => 'Юнусабад', 'placeValue' => null, 'note' => null,
            'updated' => null, 'hasReason' => false, 'priceUsd' => 500, 'pricePerM2' => null, ...$with,
        ]);
    }

    /** @param  array<string, mixed>  $with */
    public static function data(array $with = []): ListingCardData
    {
        $card = new ListingCardData(
            number: 100001,
            sourceChannel: 'kanal_test',
            sourcePostId: 4001,
            metaSource: SourceDriver::Legacy,
            origin: ListingOrigin::Legacy,
            contactMode: null,
            requestStatus: null,
            withdrawn: false,
            title: '2-комн. квартира',
            deal: Deal::RentLong,
            price: new PriceInfo('$500', '/мес', null, [], 500, null),
            market: self::market(),
            districtName: 'Юнусабад',
            districtCode: 'yunusobod',
            place: 'ЖК / ориентир',
            metroName: 'станция метро',
            metroKm: 0.7,
            centerKm: 7.0,
            area: 30.0,
            floor: 7,
            floorsTotal: 9,
            renovation: 'евроремонт',
            furniture: null,
            deposit: DepositState::Required,
            summary: 'краткая выжимка',
            originalText: 'Сдаётся квартира. Звоните: '.self::MASKED,
            sources: [new ListingSourceLink('kanal_test', 'https://t.me/kanal_test/4001')],
            duplicates: 0,
            publishedAt: CarbonImmutable::parse('2026-12-04 15:34:00', 'UTC'),
            photos: ['https://cdn.homi.test/stub/100001/1.jpg?e=0&s=stub', 'https://cdn.homi.test/stub/100001/2.jpg?e=0&s=stub', 'https://cdn.homi.test/stub/100001/3.jpg?e=0&s=stub', 'https://cdn.homi.test/stub/100001/4.jpg?e=0&s=stub'],
            lat: 41.36512,
            lon: 69.28431,
            authorKind: 'phone',
            isOwner: true,
            ownerVerified: false,
            ownerSelf: false,
            hasPhone: true,
            favorite: false,
            rentedByViewer: false,
            agentVotedByViewer: false,
            locale: 'ru',
            currency: 'USD',
        );

        return $with === [] ? $card : $card->with($with);
    }
}
