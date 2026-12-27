<?php

namespace App\Services\Listings\Channel;

use App\Enums\ChannelListingStatus;
use App\Enums\ChannelPhotoStatus;
use App\Enums\Deal;
use App\Enums\ListingOrigin;
use App\Enums\MediaVisibility;
use App\Enums\PropertyType;
use App\Models\ChannelListing;
use App\Services\Listings\LinkGuard;
use App\Services\Listings\Native\NativeListingPresenter;
use App\Services\Listings\Native\NativeView;
use App\Services\Listings\PhoneMasker;
use App\Services\Sources\Data\CityData;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\MapPoint;
use App\Services\Sources\Data\NamedCode;
use App\Services\Sources\Data\ReferenceData;
use App\Services\Sources\Legacy\Translators\SourceRefParser;
use App\Services\Sources\SourceContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

final readonly class ChannelListingPresenter
{
    public const array COLUMNS = [
        'id', 'number', 'source_channel_id', 'post_id', 'post_url', 'status', 'merged_into_id', 'deal', 'type',
        'city', 'district_code', 'landmark', 'location', 'rooms', 'floor', 'floors_total', 'area_m2', 'land_sotka',
        'price', 'currency', 'price_usd', 'pets', 'author_role', 'has_video', 'posted_at',
    ];

    public function __construct(
        private SourceContext $context,
        public ReferenceData $reference,
        public ChannelMarket $market,
        private CarbonImmutable $now,
    ) {}

    /** @return array<int|string, string|Closure> */
    public static function relations(): array
    {
        return [
            'channel:id,username',
            'photos' => static fn (HasMany $photos) => $photos->select(['channel_listing_id', 'path'])
                ->where('status', ChannelPhotoStatus::Ready->value)->whereNotNull('path'),
        ];
    }

    public function summary(ChannelListing $listing): ListingSummary
    {
        return ListingSummary::fromArray($this->present($listing, false));
    }

    public function details(#[\SensitiveParameter] ChannelListing $listing): ListingDetails
    {
        return ListingDetails::fromArray($this->present($listing, true));
    }

    public function point(ChannelListing $listing): MapPoint
    {
        $point = $listing->location ?? throw new \LogicException('Missing channel map point.');
        $price = NativeListingPresenter::formattedPrice($listing->price_usd, $listing->price, $listing->currency, $listing->deal, $this->view($listing->city));
        $tone = $this->market->verdict($listing)['tone'] ?? null;

        return MapPoint::fromArray([
            'number' => $listing->number, 'origin' => ListingOrigin::Legacy->value,
            'lat' => $point->lat, 'lon' => $point->lon, 'label' => $price['display'] ?? '—',
            'tone' => $tone === 'good' ? 'good' : null, 'priced' => $price !== null, 'usd' => $listing->price_usd,
        ]);
    }

    /** @return array<string, mixed> */
    private function present(#[\SensitiveParameter] ChannelListing $listing, bool $details): array
    {
        $view = $this->view($listing->city);
        $listed = $listing->listed();
        $verdict = $listed ? $this->market->verdict($listing) : null;
        $channel = $listed ? LinkGuard::safeName($listing->channel->username) : null;
        $url = $listed ? LinkGuard::safe($listing->post_url ?? ($channel === null ? null : "https://t.me/{$channel}/{$listing->post_id}")) : null;
        $channel ??= SourceRefParser::parse($url)?->channel;
        $photos = [];
        if ($listed) {
            foreach ($listing->photos as $photo) {
                if ($photo->path !== null) {
                    // The query makes it a media address, whose small copy the Mini App derives (`images.ts`).
                    $photos[] = Storage::disk(MediaVisibility::Public->disk())->url($photo->path).'?v=1';
                }
            }
        }
        $rooms = $listing->type === PropertyType::Room ? 1 : $listing->rooms;
        $area = $listing->area_m2 === null ? null : (float) $listing->area_m2;
        $distance = $listing->getAttribute('center_km');
        $owner = $listed ? match ($listing->author_role) {
            'owner' => true,
            'agent', 'agency' => false,
            default => null,
        } : null;

        $card = [
            'number' => $listing->number,
            'origin' => ListingOrigin::Legacy->value,
            'deal' => $listing->deal->value,
            'type' => $listing->type->value,
            'title' => $this->title($listing, $rooms, $area),
            'price' => NativeListingPresenter::formattedPrice($listing->price_usd, $listing->price, $listing->currency, $listing->deal, $view),
            'rooms' => $rooms,
            'area_total' => $area,
            'floor' => $listed ? $listing->floor : null,
            'floors_total' => $listed ? $listing->floors_total : null,
            'district' => NativeListingPresenter::district($listing->district_code, $view),
            'place' => null,
            'landmark' => $listed ? self::masked($listing->landmark) : null,
            'metro' => null,
            'center_km' => $listed && $distance !== null ? (float) $distance : null,
            'location' => $listed ? $listing->location?->toArray() : null,
            'photos' => ['preview' => array_slice($photos, 0, 3), 'count' => count($photos), 'cover' => null],
            'has_video' => $listed && $listing->has_video,
            'pets_ok' => $listed && $listing->pets === true,
            'is_owner' => $owner,
            'owner_verified' => false,
            'owner_self' => false,
            'posted' => [
                'label' => $this->t('posted'),
                'when' => $listed ? NativeListingPresenter::when($listing->posted_at, $view) : '',
                'at' => $listed ? $listing->posted_at->toIso8601String() : null,
            ],
            'status_text' => $listed ? null : $this->t($listing->status === ChannelListingStatus::Withdrawn ? 'unlisted' : $listing->status->value),
            'market' => [
                'label' => null, 'median_delta' => $verdict === null ? null : round($verdict['delta'], 4),
                'tone' => $verdict['tone'] ?? null,
            ],
            'favorite' => false,
            'viewed' => false,
            'source_ref' => $channel === null ? null : ['channel' => $channel, 'post_id' => $listing->post_id],
        ];
        if (! $details) {
            return $card;
        }

        $card['photos']['items'] = $photos;
        $card['market']['code'] = null;
        $phone = $listed && (bool) $listing->getAttribute('has_phone');
        $username = $listed && ! $phone ? LinkGuard::safeName($listing->contact_username) : null;
        $days = $listed ? (int) $listing->posted_at->setTimezone('Asia/Tashkent')->startOfDay()
            ->diffInDays($view->now->setTimezone('Asia/Tashkent')->startOfDay()) : 0;

        return $card + [
            'facts' => $listed ? $this->facts($listing, $rooms, $area) : [],
            'nearby' => [],
            'stats' => ['days_listed' => max(0, $days), 'publications' => 1, 'channels' => 1, 'views' => null],
            'price_history' => $listed ? $this->history($listing, $channel, $url) : [],
            'geo_radius_m' => null,
            'author' => $listed ? [
                'kind' => $phone ? 'phone' : 'source',
                'label' => $phone ? $this->t('contact_author') : ($channel === null ? $this->t('channel') : '@'.$channel),
                'count' => 1,
            ] : null,
            'owner_label' => null,
            'contact' => [
                'has_phone' => $phone, 'contact_url' => $username === null ? null : LinkGuard::safe("https://t.me/{$username}"),
                'contact_paid' => false, 'mode' => null, 'request' => null,
            ],
            'summary' => null,
            'offers' => [],
            'original' => ['text' => $listed ? self::masked($listing->text) : null, 'url' => $url, 'deleted' => false],
            'sources' => $channel !== null && $url !== null ? [['handle' => $channel, 'url' => $url]] : [],
            'comparison' => NativeListingPresenter::comparison($verdict['median'] ?? null, $listing->price_usd, $listing->district_code, $view),
            'owner' => ['tier' => $owner === true ? 'claimed' : null, 'mine' => false, 'listing_id' => null, 'response_minutes' => null, 'description' => null],
        ];
    }

    private function view(string $city): NativeView
    {
        $found = array_find($this->reference->cities, fn (CityData $known): bool => $known->code === $city);

        return new NativeView($this->context->locale, $this->context->currency, $this->reference->usdUzs, $found, $this->now);
    }

    private function title(#[\SensitiveParameter] ChannelListing $listing, ?int $rooms, ?float $area): string
    {
        $title = match ($listing->type) {
            PropertyType::Apartment => $rooms === null ? $this->t('title_flat_plain') : $this->t('title_flat', ['rooms' => $rooms]),
            PropertyType::House => $rooms === null ? $this->t('title_house_plain') : $this->t('title_house', ['rooms' => $rooms]),
            PropertyType::Room => $this->t('title_room'),
            PropertyType::Commercial => $this->t('title_commercial'),
            PropertyType::Land => $this->t('title_land'),
        };
        if ($area !== null) {
            $title = $this->t('title_area', ['title' => $title, 'area' => NativeListingPresenter::area($area, $this->context->locale)]);
        } elseif ($listing->land_sotka !== null) {
            $title .= ', '.$this->t('values.land', ['area' => $this->landArea($listing->land_sotka)]);
        }

        return match ($listing->deal) {
            Deal::RentLong => $title,
            Deal::RentDaily => $this->t('title_daily', ['title' => $title]),
            Deal::Sale => $this->t('title_sale', ['title' => $title]),
        };
    }

    private function landArea(string $area): string
    {
        return str_replace('.', $this->context->locale === 'en' ? '.' : ',', (string) (float) $area);
    }

    /** @return list<array{key: string, label: string, value: string}> */
    private function facts(#[\SensitiveParameter] ChannelListing $listing, ?int $rooms, ?float $area): array
    {
        $renovation = array_find($this->reference->renovations[$listing->deal->value], fn (NamedCode $code): bool => $code->code === $listing->renovation);
        $values = [
            'rooms' => $rooms === null ? null : (string) $rooms,
            'area' => $area === null ? null : $this->t('values.area', ['area' => NativeListingPresenter::area($area, $this->context->locale)]),
            'land' => $listing->land_sotka === null ? null : $this->t('values.land', ['area' => $this->landArea($listing->land_sotka)]),
            'floor' => match (true) {
                $listing->floor === null => null,
                $listing->floors_total === null => (string) $listing->floor,
                default => $this->t('values.floor_of', ['floor' => $listing->floor, 'total' => $listing->floors_total]),
            },
            'renovation' => $renovation?->name,
            'furniture' => $listing->furniture === null ? null : $this->t($listing->furniture ? 'values.furniture_yes' : 'values.furniture_no'),
            'pets' => $listing->pets === null ? null : $this->t($listing->pets ? 'values.pets_yes' : 'values.pets_no'),
        ];
        $facts = [];
        foreach ($values as $key => $value) {
            if ($value !== null) {
                $facts[] = ['key' => $key, 'label' => $this->t("facts.{$key}"), 'value' => $value];
            }
        }

        return $facts;
    }

    /** @return list<array<string, mixed>> */
    private function history(#[\SensitiveParameter] ChannelListing $listing, ?string $channel, ?string $url): array
    {
        $events = $listing->price_history ?: [['at' => $listing->posted_at->toIso8601String(), 'price_usd' => $listing->price_usd]];
        $previous = null;
        $history = [];
        foreach ($events as $event) {
            $price = $event['price_usd'];
            $change = $previous === null || $previous <= 0 || $price === null ? null : round(($price - $previous) * 100 / $previous, 1);
            $history[] = [
                'at' => $event['at'], 'channel' => $channel, 'url' => $url, 'text' => null,
                'kind' => $change === null ? 'published' : ($price < $previous ? 'price_down' : 'price_up'),
                'price_usd' => $price, 'change_pct' => $change,
            ];
            $previous = $price;
        }

        return $history;
    }

    /** Public channel text hides even the last two digits of the blocked-author label. */
    private static function masked(#[\SensitiveParameter] ?string $text): ?string
    {
        return $text === null ? null : preg_replace(PhoneMasker::MASKED_PATTERN, '+** *** ** **', PhoneMasker::mask($text));
    }

    /** @param  array<string, string|int>  $replace */
    private function t(string $key, array $replace = []): string
    {
        return (string) __("listings.{$key}", $replace, $this->context->locale);
    }
}
