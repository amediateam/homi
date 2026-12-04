<?php

namespace App\Models;

use App\Enums\ContactRequestStatus;
use App\Enums\RequestWho;
use Carbon\CarbonImmutable;
use Database\Factories\ContactRequestFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A seeker's contact request on a native owner listing (WP-85). `seeker_first_name`, `message` and `move_in` are the
 * seeker's texts: hidden from `toArray()`, kept out of every log, event and Telescope entry (WP-84, "Leak
 * protections"), and erased 90 days after the request closed (`requests:prune-texts`). Every write runs through
 * `PersonalWrites`. `previous_status` is the status an `undo` returns to; `undo_until`, `late_until` and `expires_at`
 * are the windows of the owner's answers and of the expiry.
 *
 * @property string $id
 * @property string $owner_listing_id
 * @property int $listing_number
 * @property int $seeker_id
 * @property int $owner_id
 * @property RequestWho $who
 * @property int $people
 * @property string|null $move_in
 * @property string|null $message
 * @property string|null $seeker_first_name
 * @property ContactRequestStatus $status
 * @property string|null $reason `found`, `agent` or `late`
 * @property ContactRequestStatus|null $previous_status
 * @property bool $agent_marked
 * @property CarbonImmutable|null $answered_at
 * @property CarbonImmutable|null $undo_until
 * @property CarbonImmutable|null $late_until
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $refusal_sent_at when `FinalizeDecline` sent the refusal (at most once)
 * @property CarbonImmutable|null $texts_erased_at
 * @property string|null $consent_version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ContactRequest extends Model
{
    /** @use HasFactory<ContactRequestFactory> */
    use HasFactory, HasUlids;

    public const string REASON_FOUND = 'found';

    public const string REASON_AGENT = 'agent';

    public const string REASON_LATE = 'late';

    protected $fillable = [
        'owner_listing_id', 'listing_number', 'seeker_id', 'owner_id', 'who', 'people', 'move_in', 'message',
        'seeker_first_name', 'status', 'reason', 'previous_status', 'agent_marked', 'answered_at', 'undo_until',
        'late_until', 'expires_at', 'closed_at', 'texts_erased_at', 'consent_version',
    ];

    protected $hidden = ['message', 'move_in', 'seeker_first_name'];

    /** @return BelongsTo<OwnerListing, $this> */
    public function ownerListing(): BelongsTo
    {
        return $this->belongsTo(OwnerListing::class);
    }

    /** @return BelongsTo<User, $this> */
    public function seeker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seeker_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'listing_number' => 'integer',
            'seeker_id' => 'integer',
            'owner_id' => 'integer',
            'who' => RequestWho::class,
            'people' => 'integer',
            'status' => ContactRequestStatus::class,
            'previous_status' => ContactRequestStatus::class,
            'agent_marked' => 'boolean',
            'answered_at' => 'immutable_datetime',
            'undo_until' => 'immutable_datetime',
            'late_until' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'refusal_sent_at' => 'immutable_datetime',
            'texts_erased_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
