<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $listing_id
 * @property string $main_listing_id
 * @property string $rule
 * @property int $matcher_version
 * @property list<string> $facts
 * @property CarbonImmutable $merged_at
 * @property CarbonImmutable|null $reverted_at
 * @property string|null $reverted_by
 */
class ChannelListingMerge extends Model
{
    public $timestamps = false;

    protected $fillable = ['listing_id', 'main_listing_id', 'rule', 'matcher_version', 'facts', 'merged_at', 'reverted_at', 'reverted_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['facts' => 'array', 'merged_at' => 'immutable_datetime', 'reverted_at' => 'immutable_datetime'];
    }
}
