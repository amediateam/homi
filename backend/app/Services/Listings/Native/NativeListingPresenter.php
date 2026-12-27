<?php

namespace App\Services\Listings\Native;

use App\Enums\ContactMode;
use App\Enums\Currency;
use App\Enums\Deal;
use App\Enums\ListingOrigin;
use App\Models\HarvestedMedian;
use App\Services\Listings\PhoneMasker;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\MapPoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * A native row in the shapes of WP-12 (WP-86, "The presenter"): the preview, the card and the map point, in the view's
 * locale and currency, with the texts of `lang/*\/listings.php` in the forms of the stub catalogue's native entries.
 * Every object is built through `ListingSummary::fromArray()` and `ListingDetails::fromArray()`, so `PhoneMasker` masks
 * `title`, `landmark` and `owner.description` as for any driver (DEC-52); `landmark` is masked here as well.
 *
 * - The location is the shown point (WP-84, item 5), never the true point (SEC-REQ-052); `center_km` and the map point
 *   read it too, and the card's circle is `owner.geo_radius_m` (500 m).
 * - The price: `USD` shows `$<price_usd>` with `≈ <millions> сум`; `UZS` shows the owner's own sum when the form is in
 *   `UZS`, else `price_usd` × the rate rounded to thousands, with `≈ $<price_usd>`; without a rate no `alt`.
 * - The market block and `comparison` come from the row's harvested median (DEC-78); without one they are `null`.
 * - `is_owner`, `owner_verified` and `owner_self` are `true`, `owner.tier` `self` (DEC-77); `mine`, `listing_id`, `entry` and
 *   `contact.request` are the overlay's (WP-85). The author is `{kind: phone, label: «Хозяин», count}` — no digit of the
 *   owner's number; the number itself is never read here.
 * - A row out of the feed (`paused`, `rented`, `removed`, held or withdrawn) gives the unlisted card: `status_text`
 *   «Снято с публикации», the title, price, deal and district, without description, landmark, point, centre distance,
 *   market, facts, photos, floor, pets, price history, views, the owner's listing count, response time, contact mode
 *   or publication time (`posted.when` empty, `posted.at` null, `days_listed` 0), and `contact.has_phone: false` — a
 *   listing out of the feed tells no more than its title (security review of WP-86: its numbers are sequential, so an
 *   unlisted card can be read by walking them).
 */
final class NativeListingPresenter
{
    /** The photos a preview carries. */
    private const int PREVIEW_PHOTOS = 3;

    public function summary(NativeRow $row, NativeView $view): ListingSummary
    {
        return ListingSummary::fromArray($this->preview($row, $view));
    }

    public function details(NativeRow $row, NativeView $view, NativeCardExtras $extras): ListingDetails
    {
        return ListingDetails::fromArray($this->card($row, $view, $extras));
    }

    /** The map point at the shown point; `null` for a row without one or out of the feed. */
    public function point(NativeRow $row, NativeView $view): ?MapPoint
    {
        if (! $row->listed || $row->shown === null) {
            return null;
        }

        $price = self::formattedPrice($row->priceUsd, $row->price, $row->currency, Deal::RentLong, $view);

        return MapPoint::fromArray([
            'number' => $row->number,
            'origin' => ListingOrigin::Native->value,
            'lat' => $row->shown->lat,
            'lon' => $row->shown->lon,
            'label' => $price['display'] ?? '—',
            'tone' => $row->tone === 'good' ? 'good' : null,
            'priced' => $price !== null,
            'usd' => $row->priceUsd,
        ]);
    }

    /** @return array<string, mixed> the preview in the v1 array form */
    private function preview(NativeRow $row, NativeView $view): array
    {
        $listed = $row->listed;
        $district = self::district($row->districtCode, $view);

        return [
            'number' => $row->number,
            'origin' => ListingOrigin::Native->value,
            'deal' => 'rent_long',
            'type' => $row->room ? 'room' : 'apartment',
            'title' => $this->title($row, $view),
            'price' => self::formattedPrice($row->priceUsd, $row->price, $row->currency, Deal::RentLong, $view),
            'rooms' => $row->roomsCounted(),
            'area_total' => $row->areaM2,
            'floor' => $listed ? $row->floor : null,
            'floors_total' => $listed ? $row->floorsTotal : null,
            'district' => $district,
            'place' => null,
            'landmark' => $listed && $row->landmark !== null ? PhoneMasker::mask($row->landmark) : null,
            'metro' => null,
            'center_km' => $listed && $row->shown !== null && $view->city !== null
                ? round(NativeGeometry::km($row->shown, $view->city->center), 1)
                : null,
            'location' => $listed ? $row->shown?->toArray() : null,
            'photos' => [
                'preview' => $listed ? array_slice($row->photos, 0, self::PREVIEW_PHOTOS) : [],
                'count' => $listed ? count($row->photos) : 0,
                'cover' => null,
            ],
            'has_video' => false,
            'pets_ok' => $listed && $row->pets === true,
            'is_owner' => true,
            'owner_verified' => true,
            'owner_self' => true,
            'posted' => [
                'label' => self::t('listings.posted', [], $view->locale),
                'when' => $listed ? self::when($row->publishedAt, $view) : '',
                'at' => $listed ? $row->publishedAt?->toIso8601String() : null,
            ],
            'status_text' => $listed ? null : self::t('listings.unlisted', [], $view->locale),
            'market' => [
                'label' => null,
                'median_delta' => $listed && $row->delta !== null ? round($row->delta, 4) : null,
                'tone' => $listed ? $row->tone : null,
            ],
            'favorite' => false,
            'viewed' => false,
            'source_ref' => null,
        ];
    }

    /** @return array<string, mixed> the card in the v1 array form */
    private function card(NativeRow $row, NativeView $view, NativeCardExtras $extras): array
    {
        $listed = $row->listed;
        $card = $this->preview($row, $view);
        $card['photos']['items'] = $listed ? $row->photos : [];
        $card['market']['code'] = null;

        return $card + [
            'facts' => $listed ? $this->facts($row, $view) : [],
            'nearby' => [],
            'stats' => [
                'days_listed' => ! $listed || $row->publishedAt === null ? 0 : (int) $row->publishedAt->setTimezone('Asia/Tashkent')->startOfDay()
                    ->diffInDays($view->now->setTimezone('Asia/Tashkent')->startOfDay()),
                'publications' => 1,
                'channels' => 0,
                'views' => $listed ? $extras->views : 0,
            ],
            'price_history' => ! $listed || $row->publishedAt === null ? [] : [[
                'at' => $row->publishedAt->toIso8601String(),
                'channel' => null,
                'url' => null,
                'text' => null,
                'kind' => 'published',
                'price_usd' => $row->priceUsd,
                'change_pct' => null,
            ]],
            'geo_radius_m' => $listed && $row->shown !== null ? Config::integer('owner.geo_radius_m') : null,
            'author' => ['kind' => 'phone', 'label' => self::t('listings.author', [], $view->locale), 'count' => $listed ? $extras->authorCount : 0],
            'owner_label' => null,
            'contact' => [
                'has_phone' => $listed && $row->contactMode === ContactMode::Phone,
                'contact_url' => null,
                'contact_paid' => false,
                'mode' => $listed ? $row->contactMode->value : null,
                'request' => null,
            ],
            'summary' => null,
            'offers' => [],
            'original' => ['text' => null, 'url' => null, 'deleted' => false],
            'sources' => [],
            'comparison' => $listed ? self::comparison($row->median, $row->priceUsd, $row->districtCode, $view) : null,
            'owner' => [
                'tier' => 'self',
                'mine' => false,
                'listing_id' => null,
                'response_minutes' => $listed ? $extras->responseMinutes : null,
                'description' => $listed ? $row->description : null,
            ],
        ];
    }

    private function title(NativeRow $row, NativeView $view): string
    {
        $title = match (true) {
            $row->room => self::t('listings.title_room', [], $view->locale),
            $row->rooms === null => self::t('listings.title_flat_plain', [], $view->locale),
            $row->rooms >= 5 => self::t('listings.title_flat_many', [], $view->locale),
            default => self::t('listings.title_flat', ['rooms' => $row->rooms], $view->locale),
        };

        return $row->areaM2 === null ? $title : self::t('listings.title_area', ['title' => $title, 'area' => self::area($row->areaM2, $view->locale)], $view->locale);
    }

    /** @return array{display: string, period: string|null, alt: string|null, notes: list<string>, usd: int|null, kind: null}|null */
    public static function formattedPrice(?int $priceUsd, ?int $price, ?Currency $currency, Deal $deal, NativeView $view): ?array
    {
        if ($priceUsd === null) {
            return null;
        }

        $rate = $view->usdUzs > 0 ? $view->usdUzs : 0.0;
        $sum = $currency === Currency::Uzs && $price !== null ? $price : ($rate > 0 ? (int) round($priceUsd * $rate, -3) : null);
        $usd = self::t('listings.usd', ['amount' => self::number($priceUsd, $view->locale)], $view->locale);

        if ($view->currency === Currency::Uzs->value && $sum !== null) {
            $display = self::t('listings.uzs', ['amount' => self::number($sum, $view->locale)], $view->locale);
            $alt = self::t('listings.approx', ['value' => $usd], $view->locale);
        } else {
            $display = $usd;
            $alt = $sum === null ? null : self::t('listings.approx', ['value' => self::millions($sum, $view->locale)], $view->locale);
        }

        $period = match ($deal) {
            Deal::RentLong => self::t('listings.period', [], $view->locale),
            Deal::RentDaily => self::t('listings.period_day', [], $view->locale),
            Deal::Sale => null,
        };

        return ['display' => $display, 'period' => $period, 'alt' => $alt, 'notes' => [], 'usd' => $priceUsd, 'kind' => null];
    }

    /** @return array{code: string, name: string}|null */
    public static function district(?string $code, NativeView $view): ?array
    {
        foreach ($view->city->districts ?? [] as $district) {
            if ($district->code === $code) {
                return ['code' => $district->code, 'name' => $district->name];
            }
        }

        return null;
    }

    /** The age in the catalogue's forms, from the publication's day in Asia/Tashkent. */
    public static function when(?CarbonImmutable $publishedAt, NativeView $view): string
    {
        if ($publishedAt === null) {
            return '';
        }

        $days = (int) $publishedAt->setTimezone('Asia/Tashkent')->startOfDay()->diffInDays($view->now->setTimezone('Asia/Tashkent')->startOfDay());

        return match (true) {
            $days <= 0 => self::t('listings.today', [], $view->locale),
            $days === 1 => self::t('listings.yesterday', [], $view->locale),
            default => self::choice('listings.days', $days, $view->locale),
        };
    }

    /** @return list<array{key: string, label: string, value: string}> */
    private function facts(NativeRow $row, NativeView $view): array
    {
        $locale = $view->locale;
        $value = fn (string $key, array $replace = []): string => self::t("listings.values.{$key}", $replace, $locale);
        $facts = [
            'rooms' => $row->roomsCounted() === null ? null : (string) $row->roomsCounted(),
            'area' => $row->areaM2 === null ? null : $value('area', ['area' => self::area($row->areaM2, $locale)]),
            'floor' => match (true) {
                $row->floor === null => null,
                $row->floorsTotal === null => (string) $row->floor,
                default => $value('floor_of', ['floor' => $row->floor, 'total' => $row->floorsTotal]),
            },
            'renovation' => $this->renovation($row->renovation, $locale),
            'furniture' => $row->furniture === null ? null : $value($row->furniture ? 'furniture_yes' : 'furniture_no'),
            'tenants' => $row->tenants === [] ? null : implode(', ', array_map(fn (string $tenant): string => $value($tenant), $row->tenants)),
            'pets' => $row->pets === null ? null : $value($row->pets ? 'pets_yes' : 'pets_no'),
        ];
        $list = [];

        foreach ($facts as $key => $text) {
            if ($text !== null) {
                $list[] = ['key' => $key, 'label' => self::t("listings.facts.{$key}", [], $locale), 'value' => $text];
            }
        }

        return $list;
    }

    /** The name of a cabinet renovation code in the locale (`owner.renovations`), `null` for none or an unknown code. */
    private function renovation(?string $code, string $locale): ?string
    {
        foreach (Config::array('owner.renovations') as $renovation) {
            if (is_array($renovation) && ($renovation['code'] ?? null) === $code && is_array($renovation['name'] ?? null)) {
                $name = $renovation['name'][$locale] ?? $renovation['name']['ru'] ?? null;

                return is_string($name) ? $name : null;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function comparison(?HarvestedMedian $median, ?int $priceUsd, ?string $districtCode, NativeView $view): ?array
    {
        if ($median === null || $priceUsd === null) {
            return null;
        }

        $district = $median->district_code === '' ? null : self::district($districtCode, $view);

        return [
            'value' => $median->value_usd,
            'own' => $priceUsd,
            'n' => $median->n,
            'metric' => 'month',
            'scope' => $median->district_code === '' ? 'city' : 'district',
            'rooms' => $median->rooms,
            'near_class' => null,
            'radius_km' => null,
            'district' => $district['name'] ?? null,
            'place_value' => null,
            'note' => null,
            'updated' => $median->updated->toDateString(),
            'has_reason' => false,
            'price_usd' => $priceUsd,
            'price_per_m2' => null,
        ];
    }

    /**
     * A text of the catalogue in the locale, as a string.
     *
     * @param  array<string, string|int>  $replace
     */
    private static function t(string $key, array $replace, string $locale): string
    {
        $text = __($key, $replace, $locale);

        return is_string($text) ? $text : $key;
    }

    /** A counted text of the catalogue in the locale (`:count` replaced). */
    private static function choice(string $key, int $count, string $locale): string
    {
        return trans_choice($key, $count, ['count' => $count], $locale);
    }

    /** A whole number grouped as the locale writes it: `1 200` (ru, uz), `1,200` (en). */
    private static function number(int $value, string $locale): string
    {
        return number_format($value, 0, $locale === 'en' ? '.' : ',', $locale === 'en' ? ',' : ' ');
    }

    /** An area with at most one decimal: `54`, `54,5` (ru, uz), `54.5` (en). */
    public static function area(float $value, string $locale): string
    {
        $rounded = round($value, 1);
        $decimals = $rounded === floor($rounded) ? 0 : 1;

        return number_format($rounded, $decimals, $locale === 'en' ? '.' : ',', $locale === 'en' ? ',' : ' ');
    }

    /** A sum as legacy's alternative price writes it: millions with one decimal, from a thousand millions billions. */
    private static function millions(int $sum, string $locale): string
    {
        $separator = $locale === 'en' ? '.' : ',';

        return $sum < 999_950_000
            ? self::t('listings.mln', ['value' => number_format($sum / 1_000_000, 1, $separator, '')], $locale)
            : self::t('listings.bln', ['value' => number_format($sum / 1_000_000_000, 1, $separator, '')], $locale);
    }
}
