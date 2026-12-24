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
 * names the check, the votes or the operator (`OwnerHoldNotice`). `review` is a
 * check before the first publication, with the code of the video it asks for until the video has come (WP-94), and
 * `refused` says that this check refused the listing (WP-95): HOMI publishes at once and checks afterwards (DEC-73), so
 * its own listings have neither, and only the stub scenarios do.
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

    /** Whether the listing can no longer be changed by its owner: held, in review, refused, withdrawn, let or removed. */
    public function locked(): bool
    {
        return $this->held || $this->review || $this->refused || $this->withdrawn || in_array($this->status, [OwnerListingStatus::Rented, OwnerListingStatus::Removed], true);
    }
}
