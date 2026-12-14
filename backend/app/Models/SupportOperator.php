<?php

namespace App\Models;

use App\Enums\Support\ChatState;
use Carbon\CarbonImmutable;
use Database\Factories\SupportOperatorFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Reachability and last-seen state for a configured support operator (WP-59).
 *
 * @property int $telegram_user_id
 * @property ChatState $chat_state
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class SupportOperator extends Model
{
    /** @use HasFactory<SupportOperatorFactory> */
    use HasFactory;

    protected $primaryKey = 'telegram_user_id';

    public $incrementing = false;

    protected $fillable = ['telegram_user_id', 'chat_state', 'last_seen_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['chat_state' => ChatState::class, 'last_seen_at' => 'immutable_datetime'];
    }
}
