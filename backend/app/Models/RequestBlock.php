<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\RequestBlockFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The global block of a seeker's contact requests (WP-85, BR-API-185): `requests:block` sets it, `requests:unblock`
 * lifts it; `by` names the operator and `system_user` the account the command ran as.
 *
 * @property int $user_id
 * @property string $reason
 * @property string $by
 * @property string $system_user
 * @property CarbonImmutable $created_at
 */
class RequestBlock extends Model
{
    /** @use HasFactory<RequestBlockFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'user_id';

    protected $fillable = ['user_id', 'reason', 'by', 'system_user'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['user_id' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
