<?php

namespace App\Models;

use App\Enums\Locale;
use App\Enums\Support\ChatState;
use App\Enums\Support\ThreadStatus;
use Carbon\CarbonImmutable;
use Database\Factories\SupportThreadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Metadata for one user's conversation with the support bot (WP-59); stores who talked and when, never message content.
 *
 * @property int $id
 * @property int $telegram_chat_id
 * @property int|null $user_id
 * @property Locale|null $locale
 * @property int|null $listing_number
 * @property ThreadStatus $status
 * @property ChatState|null $chat_state
 * @property CarbonImmutable|null $blocked_at
 * @property CarbonImmutable|null $last_user_message_at
 * @property CarbonImmutable|null $last_operator_message_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class SupportThread extends Model
{
    /** @use HasFactory<SupportThreadFactory> */
    use HasFactory;

    protected $fillable = ['telegram_chat_id', 'user_id', 'locale', 'listing_number', 'status', 'chat_state', 'blocked_at', 'last_user_message_at', 'last_operator_message_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'locale' => Locale::class,
            'status' => ThreadStatus::class,
            'chat_state' => ChatState::class,
            'blocked_at' => 'immutable_datetime',
            'last_user_message_at' => 'immutable_datetime',
            'last_operator_message_at' => 'immutable_datetime',
        ];
    }
}
