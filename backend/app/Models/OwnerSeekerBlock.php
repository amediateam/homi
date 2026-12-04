<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OwnerSeekerBlockFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An owner closed his flats to a seeker (WP-85, DEC-85) with «Оказался риелтором» (`agent`) or «Опоздал» (`late`):
 * the seeker's requests on that owner's listings answer `409 request_closed`. The primary key is the pair.
 *
 * @property int $owner_id
 * @property int $seeker_id
 * @property string $reason `agent` or `late`
 * @property CarbonImmutable $created_at
 */
class OwnerSeekerBlock extends Model
{
    /** @use HasFactory<OwnerSeekerBlockFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'owner_id';

    protected $fillable = ['owner_id', 'seeker_id', 'reason'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['owner_id' => 'integer', 'seeker_id' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
