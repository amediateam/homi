<?php

namespace App\Models;

use App\Casts\EncryptedJsonPayload;
use App\Enums\TelegramUpdateStatus;
use Carbon\CarbonImmutable;
use Database\Factories\TelegramUpdateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * One accepted Telegram update (WP-50); the unique (bot_id, update_id) pair is the dedup key. `payload` is the redacted
 * update encrypted with the ledger's own key (`EncryptedJsonPayload`); `chat_id` and `from_user_id` are in clear text
 * for the per-chat order and the erasure, and both are Telegram ids (personal data: never logged). Rows are pruned
 * `telegram.updates_retention_days` after they were received, and `forUser()` finds a user's rows for the erasure.
 *
 * @property int $id
 * @property int $bot_id
 * @property int $update_id
 * @property string|null $update_type
 * @property int|null $chat_id
 * @property int|null $from_user_id
 * @property array<array-key, mixed> $payload
 * @property TelegramUpdateStatus $status
 * @property string|null $error
 * @property CarbonImmutable|null $processed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class TelegramUpdate extends Model
{
    /** @use HasFactory<TelegramUpdateFactory> */
    use HasFactory;

    use Prunable;

    protected $fillable = ['bot_id', 'update_id', 'update_type', 'chat_id', 'from_user_id', 'payload', 'status', 'error', 'processed_at'];

    /** The encrypted payload is never part of an array or JSON form of the row. */
    protected $hidden = ['payload'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bot_id' => 'integer',
            'update_id' => 'integer',
            'chat_id' => 'integer',
            'from_user_id' => 'integer',
            'payload' => EncryptedJsonPayload::class,
            'status' => TelegramUpdateStatus::class,
            'processed_at' => 'immutable_datetime',
        ];
    }

    /**
     * The rows of one chat, of every bot.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForChat(Builder $query, int $chatId): Builder
    {
        return $query->where('chat_id', $chatId);
    }

    /**
     * The rows of one Telegram user, of every bot (SEC-REQ-039): their private chat with the bot (`chat_id`, which there
     * equals the user id) and every update they sent elsewhere (`from_user_id`: group messages and memberships, inline
     * callbacks without a chat). The erasure deletes them with `TelegramUpdate::query()->forUser($telegramId)->delete()`.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForUser(Builder $query, int $telegramId): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query->where('chat_id', $telegramId)->orWhere('from_user_id', $telegramId));
    }

    /**
     * Rows older than telegram.updates_retention_days are pruned by `model:prune` (daily, routes/console.php). A value
     * below one day, or no number, means 14 days, so a row is never pruned before its job could run.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $days = config('telegram.updates_retention_days');
        $days = is_int($days) && $days >= 1 ? $days : 14;

        return static::query()->where('created_at', '<', now()->subDays($days));
    }
}
