<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OwnerPhoneDenialFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An entry of the cabinet's deny list (WP-84 part B): the author key of a number the operators refused
 * (`owner:deny-phone`), never the number. A number with the key is rejected `denied` at its confirmation and at publish;
 * `owner:purge` deletes the entry three years after its last hit.
 *
 * @property string $phone_author_key
 * @property string $reason
 * @property string $added_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $last_hit_at
 */
class OwnerPhoneDenial extends Model
{
    /** @use HasFactory<OwnerPhoneDenialFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'phone_author_key';

    protected $keyType = 'string';

    protected $fillable = ['phone_author_key', 'reason', 'added_by', 'last_hit_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'last_hit_at' => 'immutable_datetime'];
    }
}
