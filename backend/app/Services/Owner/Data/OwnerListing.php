<?php

namespace App\Services\Owner\Data;

use App\Enums\ContactMode;
use App\Enums\OwnerHoldNotice;
use App\Enums\OwnerListingStatus;
use App\Enums\OwnerPhoneError;
use App\Enums\OwnerRejectReason;
use App\Services\Sources\Data\Fields;

/**
 * An owner listing (WP-80, "The owner listing object"): a ULID from its creation, a number from its first publish,
 * its state, photos, form, counters, contact mode and phone. Only the owner listing object — the show answer and the
 * owner's writes — carries the true point and the owner's own number; the list's items leave both out. `hold_reason` never
 * names the check, the votes or the operator (`OwnerHoldNotice`). The check before publication (`review`) can ask for
 * a video with a code and for more photos (`review_photos`), or refuse the listing (`refused`). Only the stubs do
 * this because HOMI checks after publication (DEC-73).
 */
final readonly class OwnerListing
{
    /** @param  list<OwnerPhoto>  $photos */
    public function __construct(
        public string $id,
        public ?int $number,
        public OwnerListingStatus $status,
        public bool $withdrawn,
        public bool $held,
        public ?OwnerHoldNotice $holdReason,
        public bool $review,
        public ?string $reviewCode,
        public bool $refused,
        public bool $reviewPhotos,
        public ?string $publishedAt,
        public array $photos,
        public OwnerListingForm $form,
        public ?OwnerListingStats $stats,
        public ContactMode $contactMode,
        public bool $phoneSet,
        public ?string $phoneDisplay,
        public ?OwnerPhoneError $phoneError,
        public ?OwnerRejectReason $rejectReason,
        public ?ShownPoint $shownPoint,
    ) {}

    /** @param  array<array-key, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $stats = Fields::nullableObject($data, 'stats');
        $shown = Fields::nullableObject($data, 'shown_point');
        $hold = Fields::nullableString($data, 'hold_reason');
        $phoneError = Fields::nullableString($data, 'phone_error');
        $reject = Fields::nullableString($data, 'reject_reason');

        return new self(
            id: Fields::string($data, 'id'),
            number: Fields::nullableInt($data, 'number'),
            status: OwnerListingStatus::tryFrom(Fields::string($data, 'status')) ?? throw new \InvalidArgumentException('The field "status" must be an owner listing status.'),
            withdrawn: Fields::bool($data, 'withdrawn'),
            held: Fields::bool($data, 'held'),
            holdReason: $hold === null ? null : (OwnerHoldNotice::tryFrom($hold) ?? throw new \InvalidArgumentException('Unknown hold reason.')),
            review: Fields::bool($data, 'review'),
            reviewCode: Fields::nullableString($data, 'review_code'),
            refused: Fields::bool($data, 'refused'),
            reviewPhotos: Fields::bool($data, 'review_photos'),
            publishedAt: Fields::nullableString($data, 'published_at'),
            photos: array_map(OwnerPhoto::fromArray(...), Fields::objects($data, 'photos')),
            form: OwnerListingForm::fromArray(Fields::object($data, 'form')),
            stats: $stats === null ? null : OwnerListingStats::fromArray($stats),
            contactMode: ContactMode::tryFrom(Fields::string($data, 'contact_mode')) ?? throw new \InvalidArgumentException('Unknown contact mode.'),
            phoneSet: Fields::bool($data, 'phone_set'),
            phoneDisplay: Fields::nullableString($data, 'phone_display'),
            phoneError: $phoneError === null ? null : (OwnerPhoneError::tryFrom($phoneError) ?? throw new \InvalidArgumentException('Unknown phone error.')),
            rejectReason: $reject === null ? null : (OwnerRejectReason::tryFrom($reject) ?? throw new \InvalidArgumentException('Unknown reject reason.')),
            shownPoint: $shown === null ? null : ShownPoint::fromArray($shown),
        );
    }

    /** The lock on the form, the contact mode and publish. Photos have their own rule during review. */
    public function locked(): bool
    {
        return $this->held || $this->review || $this->refused || $this->withdrawn || in_array($this->status, [OwnerListingStatus::Rented, OwnerListingStatus::Removed], true);
    }

    public function inReview(): bool
    {
        return $this->review && ! $this->withdrawn && ! in_array($this->status, [OwnerListingStatus::Rented, OwnerListingStatus::Removed], true);
    }

    /** A request for photos can clear in the middle of a batch, so the whole review allows them (WP-113). */
    public function photosLocked(): bool
    {
        return $this->locked() && ! $this->inReview();
    }
}
