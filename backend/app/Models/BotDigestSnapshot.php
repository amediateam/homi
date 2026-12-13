<?php

namespace App\Models;

use Database\Factories\BotDigestSnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @phpstan-type DigestBody array{
 *     header: string,
 *     rows: list<array{number: int, html: string}>,
 *     headings: array<int, string>,
 *     footer: string|null,
 *     keyboard: list<list<array{number: int|null, button: array<string, mixed>}>>
 * }
 *
 * @property int $id
 * @property int $user_id
 * @property int $chat_id
 * @property int $message_id
 * @property string $locale
 * @property DigestBody $body
 */
class BotDigestSnapshot extends Model
{
    /** @use HasFactory<BotDigestSnapshotFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'chat_id', 'message_id', 'locale', 'body'];

    protected $hidden = ['body'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['user_id' => 'integer', 'chat_id' => 'integer', 'message_id' => 'integer', 'body' => 'array'];
    }
}
