<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ChannelPhoneDenialFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $author_key
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $last_hit_at
 */
class ChannelPhoneDenial extends Model
{
    /** @use HasFactory<ChannelPhoneDenialFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'author_key';

    protected $keyType = 'string';

    protected $fillable = ['author_key', 'last_hit_at'];

    protected $hidden = ['author_key'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'last_hit_at' => 'immutable_datetime'];
    }
}
