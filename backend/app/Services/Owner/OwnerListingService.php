<?php

namespace App\Services\Owner;

use App\Enums\ContactMode;
use App\Enums\Currency;
use App\Enums\OwnerListingStatus;
use App\Enums\RedactionCause;
use App\Exceptions\Owner\OwnerLimitReached;
use App\Exceptions\Owner\OwnerListingLocked;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Notices\OwnerNoticeRedactor;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\Data\OwnerListingForm;
use App\Services\Privacy\ErasureLedger;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Data\ReferenceData;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Drafts and the form of the owner cabinet (WP-84, "Drafts and the form"). Every method takes a listing the caller's
 * own query found (`whereBelongsTo`), locks its row, and writes through `PersonalWrites`.
 *
 * - `draft()`: the caller's untouched draft — no form key set beyond the defaults (the city of the settings aside) and
 *   no photo — whatever the limit (DEV-054); else `OwnerLimitReached` (`account`) while `limits.listings` listings
 *   count (`active` or `paused`, not withdrawn); else a new draft in the city of the user's settings.
 * - `update()`: the sent keys; `room` clears `rooms`; a district must belong to the city (a city change drops a district
 *   that no longer does); a point must lie inside the country and the city (`errors.point`; without loaded boundaries
 *   every point is refused and logged once); `floor ≤ floors_total`; a listing that is not a draft refuses an
 *   implausible monthly rent (`errors.price`, DEC-119) and, by the same exception to DEC-80, a change that leaves it
 *   without a city (`errors.city`) or without both `rooms` and `room` (`errors.rooms`), which `OwnerPublisher` would
 *   not publish; its photos are not checked here; `price_usd` from the reference rate; a moved point gets a new shown
 *   point. Any other change of a published listing is live at once (DEC-80); its description change sets off
 *   `OwnerListingChanges`.
 * - `destroy()`: a draft or a rejected listing, with its photo references, and an `owner_listing` entry `delete` in the
 *   erasure ledger after the commit (`OwnerRetention`); anything else is locked.
 */
final class OwnerListingService
{
    /** The form keys whose value differs from the defaults in an untouched draft (the city of the settings aside). */
    private const array CONTENT = [
        'district_code', 'landmark', 'location', 'rooms', 'floor', 'floors_total', 'area_m2', 'price', 'renovation',
        'furniture', 'pets', 'description',
    ];

    private ?ReferenceData $reference = null;

    public function __construct(
        private readonly PlaceLookup $places,
        private readonly SourceManager $sources,
        private readonly OwnerPhotoService $photos,
        private readonly OwnerListingChanges $changes,
        private readonly ErasureLedger $ledger,
        private readonly OwnerNoticeRedactor $redactor,
    ) {}

    /** @return array{0: OwnerListing, 1: bool} the draft and whether it was created */
    public function draft(User $user): array
    {
        return PersonalWrites::run(fn (): array => DB::transaction(function () use ($user): array {
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            $untouched = OwnerListing::query()->whereBelongsTo($user)->where('status', OwnerListingStatus::Draft)
                ->where('room', false)->whereDoesntHave('photos')
                ->where(function ($query): void {
                    foreach (self::CONTENT as $column) {
                        $query->whereNull($column);
                    }
                })
                ->latest()->get()
                ->first(fn (OwnerListing $draft): bool => $draft->tenants === [] && $draft->currency === Currency::Usd);

            if ($untouched !== null) {
                return [$untouched, false];
            }

            $open = OwnerListing::query()->whereBelongsTo($user)->where('status', OwnerListingStatus::Draft)
                ->latest('updated_at')->limit(Config::integer('owner.drafts.max_open'))->get();

            if ($open->count() >= Config::integer('owner.drafts.max_open')) {
                return [$open->firstOrFail(), false];
            }

            $limit = Config::integer('owner.limits.listings');
            $counted = OwnerListing::query()->whereBelongsTo($user)->whereIn('status', OwnerListing::COUNTED)->whereNull('withdrawn_at')->count();

            if ($counted >= $limit) {
                throw new OwnerLimitReached('account', $limit);
            }

            $draft = new OwnerListing(['city' => $user->settings?->city]);
            $draft->user()->associate($user);
            $draft->save();

            return [$draft, true];
        }));
    }

    /** @param  array<string, mixed>  $changes  `UpdateOwnerListingRequest::changes()` */
    public function update(OwnerListing $listing, array $changes): OwnerListing
    {
        return PersonalWrites::run(fn (): OwnerListing => DB::transaction(function () use ($listing, $changes): OwnerListing {
            $locked = OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->locked()) {
                throw new OwnerListingLocked;
            }

            $before = ['location' => $locked->location, 'description' => $locked->description];
            $this->apply($locked, $changes);
            $this->check($locked, $changes);

            if (array_key_exists('price', $changes) || array_key_exists('currency', $changes)) {
                $locked->price_usd = $this->priceUsd($locked->price, $locked->currency);
            }

            $moved = $locked->location === null || $before['location'] === null
                ? $locked->location !== $before['location']
                : ! ($locked->location->lat === $before['location']->lat && $locked->location->lon === $before['location']->lon);

            if ($moved) {
                $locked->shown_location = $locked->location === null || ! ShownPoint::available() ? null : ShownPoint::for($locked->user_id, $locked->location);
            }

            $locked->save();

            if ($locked->description !== $before['description']) {
                $this->changes->changed($locked, 'description');
            }

            return $locked;
        }));
    }

    /** The way a seeker reaches the owner: `request` or `phone`; a locked listing is refused. */
    public function contactMode(OwnerListing $listing, string $mode): OwnerListing
    {
        return PersonalWrites::run(fn (): OwnerListing => DB::transaction(function () use ($listing, $mode): OwnerListing {
            $locked = OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->locked()) {
                throw new OwnerListingLocked;
            }

            $locked->forceFill(['contact_mode' => ContactMode::from($mode)])->save();

            return $locked;
        }));
    }

    public function destroy(OwnerListing $listing): void
    {
        $hash = OwnerRetention::hashOf($listing->id);

        PersonalWrites::run(fn () => DB::transaction(function () use ($listing, $hash): void {
            $locked = OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [OwnerListingStatus::Draft, OwnerListingStatus::Rejected], true)) {
                throw new OwnerListingLocked;
            }

            $this->photos->forget($locked);
            $this->redactor->forRequests(OwnerRetention::requestIds($locked->id), RedactionCause::Erased);
            $locked->delete();
            DB::afterCommit(fn () => $this->ledger->record(ErasureLedger::KIND_OWNER_LISTING, $hash, ErasureLedger::MODE_DELETE));
        }));
    }

    /** @param  array<string, mixed>  $changes */
    private function apply(OwnerListing $listing, array $changes): void
    {
        foreach ($changes as $key => $value) {
            match ($key) {
                'lat', 'lon' => null,
                'tenants' => $listing->tenants = is_array($value) ? array_values(array_filter($value, is_string(...))) : [],
                'area_m2' => $listing->area_m2 = $value === null ? null : number_format((float) $value, 1, '.', ''),
                default => in_array($key, OwnerListingForm::KEYS, true) ? $listing->setAttribute($key, $value) : null,
            };
        }

        if (array_key_exists('lat', $changes)) {
            $listing->location = is_numeric($changes['lat']) && is_numeric($changes['lon'] ?? null)
                ? new GeoPoint(round((float) $changes['lat'], 5), round((float) $changes['lon'], 5))
                : null;
        }

        if ($listing->room) {
            $listing->rooms = null;
        }

        if (array_key_exists('city', $changes) && ! array_key_exists('district_code', $changes) && $listing->district_code !== null
            && ! in_array($listing->district_code, $this->districts($listing->city) ?? [], true)) {
            $listing->district_code = null;
        }
    }

    /** @param  array<string, mixed>  $changes */
    private function check(OwnerListing $listing, array $changes): void
    {
        $errors = [];
        $districts = $this->districts($listing->city);

        if ($listing->city !== null && $districts === null) {
            $errors['city'] = 'The city is not one of the reference.';
        }

        if ($listing->district_code !== null && ! in_array($listing->district_code, $districts ?? [], true)) {
            $errors['district_code'] = 'The district does not belong to the city.';
        }

        if ($listing->location !== null && (array_key_exists('lat', $changes) || array_key_exists('city', $changes)) && ! $this->pointAllowed($listing->location, $listing->city)) {
            $errors['point'] = 'The point must lie inside the country and the city.';
        }

        if ($listing->floor !== null && $listing->floors_total !== null && $listing->floor > $listing->floors_total) {
            $errors['floor'] = 'The floor must not be above the floors of the building.';
        }

        if ($listing->status !== OwnerListingStatus::Draft) {
            $errors += self::lostParts($listing, $changes);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * What a listing that is not a draft would lose by the sent keys. A part that was missing before and is not sent
     * refuses nothing, so an unrelated save of such a listing passes.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, string>
     */
    private static function lostParts(OwnerListing $listing, array $changes): array
    {
        $errors = [];

        if (array_key_exists('city', $changes) && $listing->city === null) {
            $errors['city'] = 'The city is missing.';
        }

        if ((array_key_exists('rooms', $changes) || array_key_exists('room', $changes)) && $listing->rooms === null && ! $listing->room) {
            $errors['rooms'] = 'The rooms are missing.';
        }

        if ((array_key_exists('price', $changes) || array_key_exists('currency', $changes)) && ! self::plausible($listing->price, $listing->currency)) {
            $errors['price'] = 'The monthly rent is not plausible.';
        }

        return $errors;
    }

    /** Whether a monthly rent lies in the plausible range of its currency (DEC-119); no price is not plausible. */
    public static function plausible(?int $price, Currency $currency): bool
    {
        $range = Config::array('owner.price_plausible.'.$currency->value);

        return $price !== null && $price >= (int) ($range[0] ?? PHP_INT_MAX) && $price <= (int) ($range[1] ?? 0);
    }

    private function pointAllowed(GeoPoint $point, ?string $city): bool
    {
        if (! $this->places->loaded()) {
            if (Cache::add('owner:boundaries-missing-logged', true, 3600)) {
                Log::error('The owner cabinet refuses every point: no boundaries are loaded (php artisan geo:load-boundaries).');
            }

            return false;
        }

        return $this->places->inside($point, $city);
    }

    /**
     * The whole USD of a price at the reference rate; null without a price or above the column's range. Also read by
     * `owner:reprice` and `DemandEstimator`.
     */
    public function priceUsd(?int $price, Currency $currency): ?int
    {
        if ($price === null) {
            return null;
        }

        $usd = $currency === Currency::Usd ? $price : (int) round($price / max($this->reference()->usdUzs, 1.0));

        return $usd > 2_147_483_647 ? null : $usd;
    }

    /** @return list<string>|null the district codes of a reference city, null for no or an unknown city (also `DemandEstimator`) */
    public function districts(?string $city): ?array
    {
        if ($city === null) {
            return null;
        }

        foreach ($this->reference()->cities as $known) {
            if ($known->code === $city) {
                return array_map(fn ($district): string => $district->code, $known->districts);
            }
        }

        return null;
    }

    private function reference(): ReferenceData
    {
        $context = new SourceContext(Config::string('app.locale'), Currency::Usd->value);

        return $this->reference ??= $this->sources->reference('source.reference', $context)->source->reference($context);
    }
}
