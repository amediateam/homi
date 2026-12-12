<?php

namespace App\Services\Owner;

use App\Enums\OwnerListingStatus;
use App\Enums\OwnerPhoneError;
use App\Enums\OwnerRejectReason;
use App\Exceptions\Owner\OwnerListingLocked;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Listings\AuthorKey;
use App\Services\Listings\ListingRefs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The owner's number (WP-84 part B, "The phone window and the number").
 *
 * - `open()` — `POST /owner/listings/{id}/phone-request`: the window is open for `owner.phone_window_minutes` (10)
 *   from now, a second call extends it, and `phone_error` is cleared; the owner's other open windows close, so the
 *   contact goes to the listing he asked it for last.
 * - `accept()` — the seam WP-88's contact branch calls before WP-50's redactor hashes the contact: the newest listing
 *   of the sender whose window is open takes the number (none → `null`, the contact goes on as today). A contact of
 *   someone else → `not_own`; a number that is not Uzbek → `not_uz`; else the number, its author key, the consent of
 *   the phone step, the window closed, and the `denied` and `limit` checks — a refused number rejects the listing
 *   (`status: rejected`, `reject_reason`). A published listing (one with a number) keeps its previous number instead:
 *   a refused new number is not stored and the listing stays as it was, so a number cannot be swapped onto a listing
 *   in the feed past the checks. The realtor signal is the publish's matter and never rejects. The Mini App learns the
 *   outcome from its poll of `GET /owner/listings/{id}`. A new number on a listing with a number moves its filed
 *   author in `listing_refs` to the new key after the commit (WP-86, spec review), so blocks and the overlay follow
 *   the key votes already read.
 *
 * The number arrives as an `OwnerPhone`, so no plain number is an argument of a frame of this class. The locks follow
 * the cabinet's order (`OwnerPublisher`): the number's key, the account, the listing.
 */
final class PhoneWindow
{
    public function __construct(
        private readonly OwnerChecks $checks,
        private readonly ListingRefs $refs,
        private readonly AccessGate $access,
    ) {}

    public function open(OwnerListing $listing): OwnerListing
    {
        return PersonalWrites::run(fn (): OwnerListing => DB::transaction(function () use ($listing): OwnerListing {
            User::query()->whereKey($listing->user_id)->lockForUpdate()->first();
            $locked = OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->locked() || $locked->status === OwnerListingStatus::Rejected) {
                throw new OwnerListingLocked;
            }

            OwnerListing::query()->where('user_id', $locked->user_id)->whereKeyNot($locked->getKey())
                ->whereNotNull('phone_window_until')->update(['phone_window_until' => null]);

            $locked->forceFill([
                'phone_window_until' => now()->addMinutes(Config::integer('owner.phone_window_minutes')),
                'phone_error' => null,
            ])->save();

            return $locked;
        }));
    }

    public function hasOpenWindow(User $owner): bool
    {
        return $this->openListings($owner)->exists();
    }

    /** @return Builder<OwnerListing> */
    private function openListings(User $owner): Builder
    {
        return OwnerListing::query()->whereBelongsTo($owner)->where('phone_window_until', '>', now())
            ->whereNull('held_at')->whereNull('withdrawn_at')
            ->whereNotIn('status', [...OwnerListing::GONE, OwnerListingStatus::Rejected->value]);
    }

    public function accept(int $senderTelegramId, #[SensitiveParameter] int $contactUserId, OwnerPhone $phone): ?OwnerListing
    {
        return $this->acceptWithOutcome($senderTelegramId, $contactUserId, $phone)->listing;
    }

    public function acceptWithOutcome(int $senderTelegramId, #[SensitiveParameter] int $contactUserId, OwnerPhone $phone): PhoneWindowOutcome
    {
        $outcome = $this->take($senderTelegramId, $contactUserId, $phone);
        $listing = $outcome->listing;

        if ($listing?->number !== null && $listing->phone_author_key !== null && $listing->wasChanged('phone_author_key')) {
            $this->refs->refreshNativeAuthor($listing->number, new AuthorKey($listing->phone_author_key, 'phone'));
        }

        return $outcome;
    }

    private function take(int $senderTelegramId, #[SensitiveParameter] int $contactUserId, OwnerPhone $phone): PhoneWindowOutcome
    {
        return PersonalWrites::run(fn (): PhoneWindowOutcome => DB::transaction(function () use ($senderTelegramId, $contactUserId, $phone): PhoneWindowOutcome {
            $user = User::query()->where('telegram_user_id', $senderTelegramId)->first();

            if ($user === null || $this->access->peek($user)->refusal() !== null || ! $this->hasOpenWindow($user)) {
                return new PhoneWindowOutcome(null);
            }

            $own = $contactUserId === $senderTelegramId && $phone->uzbek();
            $key = $own ? (AuthorKey::forPhone($phone->reveal()) ?? throw new SourceUnavailable) : null;
            $this->checks->lockPhone($key?->key);

            $listing = OwnerListing::query()->whereBelongsTo($user)->where('phone_window_until', '>', now())
                ->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->first();

            if ($listing === null || $listing->locked() || $listing->status === OwnerListingStatus::Rejected
                || ! $listing->phone_window_until?->isFuture()) {
                return new PhoneWindowOutcome(null);
            }

            if ($contactUserId !== $senderTelegramId) {
                $listing->forceFill(['phone_error' => OwnerPhoneError::NotOwn])->save();

                return new PhoneWindowOutcome($listing);
            }

            if (! $phone->uzbek()) {
                $listing->forceFill(['phone_error' => OwnerPhoneError::NotUz])->save();

                return new PhoneWindowOutcome($listing);
            }

            if ($key === null) {
                return new PhoneWindowOutcome($listing);
            }

            $listing->forceFill([
                'phone' => $phone,
                'phone_author_key' => $key->key,
                'phone_error' => null,
                'phone_window_until' => null,
                'phone_consented_at' => now(),
                'phone_consent_version' => Config::string('owner.consent_version'),
            ]);

            $reason = match (true) {
                $this->checks->denied($listing) => OwnerRejectReason::Denied,
                $this->checks->limitReached($listing) => OwnerRejectReason::Limit,
                default => null,
            };

            if ($reason !== null && $listing->number !== null) {
                $listing->forceFill([
                    'phone' => $listing->getOriginal('phone'),
                    'phone_author_key' => $listing->getOriginal('phone_author_key'),
                    'phone_consented_at' => $listing->getOriginal('phone_consented_at'),
                    'phone_consent_version' => $listing->getOriginal('phone_consent_version'),
                ]);
            } elseif ($reason !== null) {
                $listing->forceFill(['status' => OwnerListingStatus::Rejected, 'reject_reason' => $reason]);
            }

            $listing->save();

            return new PhoneWindowOutcome($listing, $reason);
        }));
    }
}
