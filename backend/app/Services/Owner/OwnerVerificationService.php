<?php

namespace App\Services\Owner;

use App\Enums\Owner\OwnerOutcome;
use App\Models\OwnerVerification;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * The owner verification of `/owner` (WP-56, BR-BOT-081 … BR-BOT-084): one row per user in `owner_verifications` with
 * the keyed hash of his own number and the date — the only writer of that table.
 *
 * `verify()` takes the hash the update ledger already made (`message.contact.phone_hmac`, WP-50), never a number: the
 * same number again refreshes the date, another one replaces the hash; each writes the version of the consent notice
 * the user agreed to (`bot.owner_consent_version`, security review S7). In Wave 1 it answers `VerifiedNoListings`
 * whatever the hash: no listing source can supply a comparable hash yet (Q-API-062), so no matcher runs and no badge is
 * written; the verification is kept so that it takes effect once one can. `remove()` deletes the row; a user without
 * one is no error.
 */
final class OwnerVerificationService
{
    /** A hash of `PhoneHmac`: HMAC-SHA-256 in lower-case hex. */
    private const string HMAC = '/^[0-9a-f]{64}$/D';

    public function statusOf(User $user): ?OwnerVerification
    {
        return OwnerVerification::query()->where('user_id', $user->id)->first();
    }

    /**
     * Stores the hash and the date of now for the user (insert or update in one statement).
     *
     * @throws InvalidArgumentException for a value that is not a hash of `PhoneHmac` — a raw number never gets here
     */
    public function verify(User $user, string $phoneHmac): OwnerOutcome
    {
        if (preg_match(self::HMAC, $phoneHmac) !== 1) {
            throw new InvalidArgumentException('An owner verification stores the keyed hash of a number only.');
        }

        $now = now();
        $version = (string) Config::get('bot.owner_consent_version');

        OwnerVerification::query()->upsert(
            [['user_id' => $user->id, 'phone_hmac' => $phoneHmac, 'verified_at' => $now, 'consent_version' => $version, 'created_at' => $now, 'updated_at' => $now]],
            ['user_id'],
            ['phone_hmac', 'verified_at', 'consent_version', 'updated_at'],
        );

        return OwnerOutcome::VerifiedNoListings;
    }

    public function remove(User $user): bool
    {
        return OwnerVerification::query()->where('user_id', $user->id)->delete() > 0;
    }
}
