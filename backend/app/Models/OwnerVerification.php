<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OwnerVerificationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's own phone number confirmed through `/owner` (WP-56, BR-BOT-081): only its keyed hash (`PhoneHmac`, WP-50)
 * and the date of the confirmation, one row per user. Written only by `App\Services\Owner\OwnerVerificationService`;
 * no number, no name, no contact payload is ever stored (SEC-REQ-036, SEC-REQ-037). The date is also the record of the
 * user's consent: it is set only when the user shared his own contact through the `request_contact` button. Gone with
 * the user (`config/erasure.php`).
 *
 * @property int $id
 * @property int $user_id
 * @property string $phone_hmac
 * @property CarbonImmutable $verified_at
 * @property string $consent_version
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class OwnerVerification extends Model
{
    /** @use HasFactory<OwnerVerificationFactory> */
    use HasFactory;

    /** No `user_id`: a row gets its owner only through the service, which names the user explicitly. */
    protected $fillable = ['phone_hmac', 'verified_at', 'consent_version'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'verified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
