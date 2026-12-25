<?php

namespace App\Models;

use App\Casts\GeoPointCast;
use App\Casts\OwnerPhoneCast;
use App\Enums\ContactMode;
use App\Enums\Currency;
use App\Enums\OwnerHoldReason;
use App\Enums\OwnerListingStatus;
use App\Enums\OwnerPhoneError;
use App\Enums\OwnerRejectReason;
use App\Services\Owner\OwnerPhone;
use App\Services\Sources\Data\GeoPoint;
use Carbon\CarbonImmutable;
use Database\Factories\OwnerListingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * An owner listing (WP-84, DEC-70): HOMI's own listing, a draft until its first publish gives it a number. Every query
 * of the cabinet is scoped to its owner (`whereBelongsTo($user)`), so a foreign id is not found (SEC-REQ-014).
 * `location` is the true point, `shown_location` the point every public use reads (SEC-REQ-052). The cabinet's writes
 * run through `PersonalWrites`; Telescope keeps no entry of this model. `phone` is an `OwnerPhone` (`[hidden]` wherever
 * it is printed) and stays out of `toArray()`; its digits are read only by `phoneForOwnerView()` and
 * `phoneForDisclosure()` (DEC-72, `PhoneLeakTest`).
 *
 * @property string $id
 * @property int $user_id
 * @property int|null $number
 * @property OwnerListingStatus $status
 * @property CarbonImmutable|null $withdrawn_at
 * @property CarbonImmutable|null $held_at
 * @property CarbonImmutable|null $hold_reminded_at
 * @property OwnerHoldReason|null $hold_reason
 * @property string|null $withdraw_reason
 * @property string|null $photo_token
 * @property string|null $photo_set the photos the copies under `photo_token` show (`PublicPhotoWriter::signature()`)
 * @property list<string>|null $paused_edits
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $left_feed_at
 * @property CarbonImmutable|null $purged_at
 * @property string|null $city
 * @property string|null $district_code
 * @property string|null $landmark
 * @property GeoPoint|null $location
 * @property GeoPoint|null $shown_location
 * @property bool $room
 * @property int|null $rooms
 * @property int|null $floor
 * @property int|null $floors_total
 * @property string|null $area_m2
 * @property int|null $price
 * @property Currency $currency
 * @property int|null $price_usd
 * @property string|null $renovation
 * @property bool|null $furniture
 * @property bool|null $pets
 * @property list<string> $tenants
 * @property string|null $description
 * @property ContactMode $contact_mode
 * @property OwnerPhone|null $phone
 * @property string|null $phone_author_key
 * @property OwnerPhoneError|null $phone_error
 * @property OwnerRejectReason|null $reject_reason
 * @property CarbonImmutable|null $phone_window_until
 * @property CarbonImmutable|null $phone_consented_at
 * @property string|null $phone_consent_version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class OwnerListing extends Model
{
    /** @use HasFactory<OwnerListingFactory> */
    use HasFactory, HasUlids;

    /** The statuses that count against the limits: in the feed or paused by the owner (drafts never count). */
    public const array COUNTED = ['active', 'paused'];

    /** The statuses after which a listing has left the feed for good. */
    public const array GONE = ['rented', 'removed'];

    protected $fillable = [
        'status', 'city', 'district_code', 'landmark', 'location', 'shown_location', 'room', 'rooms', 'floor',
        'floors_total', 'area_m2', 'price', 'currency', 'price_usd', 'renovation', 'furniture', 'pets', 'tenants',
        'description', 'contact_mode', 'paused_edits', 'photo_token', 'photo_set',
    ];

    /** @var list<string> */
    protected $hidden = ['phone', 'phone_author_key', 'location'];

    protected $attributes = [
        'status' => 'draft',
        'room' => false,
        'currency' => 'USD',
        'tenants' => '[]',
        'contact_mode' => 'request',
    ];

    public function newUniqueId(): string
    {
        return (string) Str::ulid();
    }

    /** Whether a confirmed number is stored; its digits are not read. */
    public function hasPhone(): bool
    {
        return $this->phone !== null;
    }

    /** The owner's own number in display form, `+998 90 123-45-67`, for the owner listing object only (DEC-72). */
    public function phoneForOwnerView(): ?string
    {
        $digits = $this->phone?->reveal();

        if ($digits === null) {
            return null;
        }

        return preg_match('/^\+998(\d{2})(\d{3})(\d{2})(\d{2})$/', $digits, $m) === 1
            ? "+998 {$m[1]} {$m[2]}-{$m[3]}-{$m[4]}"
            : $digits;
    }

    /** The number in E.164 for `NativeContact` (WP-85), the one path that discloses it to a seeker. */
    public function phoneForDisclosure(): ?string
    {
        return $this->phone?->reveal();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<OwnerListingPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(OwnerListingPhoto::class)->orderBy('position');
    }

    /** @return HasMany<OwnerCheckResult, $this> */
    public function checkResults(): HasMany
    {
        return $this->hasMany(OwnerCheckResult::class);
    }

    /** @return HasMany<OwnerListingOpen, $this> */
    public function opens(): HasMany
    {
        return $this->hasMany(OwnerListingOpen::class);
    }

    /** Whether the owner can no longer change it: held, withdrawn, let or removed (`OwnerListingLocked`). */
    public function locked(): bool
    {
        return $this->held_at !== null || $this->withdrawn_at !== null || in_array($this->status->value, self::GONE, true);
    }

    /** Whether the listing is in the feed: active, neither held nor withdrawn. */
    public function listed(): bool
    {
        return $this->status === OwnerListingStatus::Active && $this->held_at === null && $this->withdrawn_at === null;
    }

    /**
     * Whether a stranger may learn that its number exists: published once and neither held, withdrawn nor purged. Any
     * other listing answers everybody but its owner exactly as an unknown number does (`404 not_found`), because the
     * numbers are sequential. `whereKnown()` is the same rule as a query.
     */
    public function known(): bool
    {
        return $this->number !== null && $this->published_at !== null && $this->held_at === null && $this->withdrawn_at === null
            && $this->purged_at === null && in_array($this->status->value, [...self::COUNTED, ...self::GONE], true);
    }

    /**
     * Only the listings that are `known()`, in SQL.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWhereKnown(Builder $query): void
    {
        $query->whereNotNull('number')->whereNotNull('published_at')->whereNull('held_at')->whereNull('withdrawn_at')
            ->whereNull('purged_at')->whereIn('status', [...self::COUNTED, ...self::GONE]);
    }

    /**
     * Only the listings on hold that wait for an operator: neither withdrawn nor let or removed since.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWhereOnHold(Builder $query): void
    {
        $query->whereNotNull('held_at')->whereNull('withdrawn_at')->whereIn('status', self::COUNTED);
    }

    /** Whether its public photo copies may exist: in the feed, or paused by its owner (WP-84, "Photos"). */
    public function showsPhotos(): bool
    {
        return in_array($this->status->value, self::COUNTED, true) && $this->held_at === null && $this->withdrawn_at === null && $this->number !== null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => OwnerListingStatus::class,
            'hold_reason' => OwnerHoldReason::class,
            'currency' => Currency::class,
            'contact_mode' => ContactMode::class,
            'withdrawn_at' => 'immutable_datetime',
            'held_at' => 'immutable_datetime',
            'hold_reminded_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'left_feed_at' => 'immutable_datetime',
            'purged_at' => 'immutable_datetime',
            'location' => GeoPointCast::class,
            'shown_location' => GeoPointCast::class,
            'room' => 'boolean',
            'rooms' => 'integer',
            'floor' => 'integer',
            'floors_total' => 'integer',
            'area_m2' => 'decimal:1',
            'price' => 'integer',
            'price_usd' => 'integer',
            'furniture' => 'boolean',
            'pets' => 'boolean',
            'tenants' => 'array',
            'paused_edits' => 'array',
            'phone' => OwnerPhoneCast::class,
            'phone_error' => OwnerPhoneError::class,
            'reject_reason' => OwnerRejectReason::class,
            'phone_window_until' => 'immutable_datetime',
            'phone_consented_at' => 'immutable_datetime',
        ];
    }
}
