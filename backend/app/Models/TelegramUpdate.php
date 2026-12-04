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
 * update encrypted with the ledger's own key (`EncryptedJsonPayload`); `chat_id` is in clear text for the per-chat
 * order and the erasure, and in a private chat it is the user's Telegram id (personal data: never logged). Rows are
 * pruned `telegram.updates_retention_days` after they were received, and `forChat()` deletes a user's rows on erasure.
 *
 * @property int $id
 * @property int $bot_id
 * @property int $update_id
 * @property string|null $update_type
 * @property int|null $chat_id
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

    protected $fillable = ['bot_id', 'update_id', 'update_type', 'chat_id', 'payload', 'status', 'error', 'processed_at'];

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
            'payload' => EncryptedJsonPayload::class,
            'status' => TelegramUpdateStatus::class,
            'processed_at' => 'immutable_datetime',
        ];
    }

    /**
     * The rows of one chat, of every bot (SEC-REQ-039): the erasure deletes a user's ledger rows with
     * `TelegramUpdate::query()->forChat($telegramId)->delete()`.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForChat(Builder $query, int $chatId): Builder
    {
        return $query->where('chat_id', $chatId);
    }

    /**
     * Rows older than telegram.updates_retention_days are pruned by `model:prune` (daily, routes/console.php).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays((int) config('telegram.updates_retention_days', 14)));
    }
}
