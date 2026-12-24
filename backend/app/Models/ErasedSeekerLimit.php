<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ErasedSeekerLimitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A limit that survives a seeker's erasure (WP-85): the owner `owner_id` closed his flats to the subject, or — without
 * an owner — the subject sent `requests` requests on the day of the erasure. Read and written only by
 * `App\Services\Requests\ErasedSeekerLimits`; no row counts from its `expires_at` on.
 *
 * @property int $id
 * @property string $subject_hash the keyed hash of the Telegram id (`App\Services\Privacy\SubjectKey`)
 * @property string $key_id the key that made the hash (`SubjectKey::keyId()`)
 * @property int|null $owner_id
 * @property int|null $requests
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $created_at
 */
class ErasedSeekerLimit extends Model
{
    /** @use HasFactory<ErasedSeekerLimitFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    protected $fillable = ['subject_hash', 'key_id', 'owner_id', 'requests', 'expires_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['owner_id' => 'integer', 'requests' => 'integer', 'expires_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
