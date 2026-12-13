<?php

namespace App\Models;

use App\Enums\NoticeKind;
use Carbon\CarbonImmutable;
use Database\Factories\BotNoticeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\Config;

/**
 * @property string $id
 * @property NoticeKind $kind
 * @property string $subject
 * @property string $occasion
 * @property int $user_id
 * @property string $status
 * @property string|null $fail_reason
 * @property int|null $chat_id
 * @property int|null $message_id
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $sent_at
 */
class BotNotice extends Model
{
    /** @use HasFactory<BotNoticeFactory> */
    use HasFactory, HasUlids, Prunable;

    protected $fillable = ['kind', 'subject', 'occasion', 'user_id', 'status', 'fail_reason', 'chat_id', 'message_id', 'claimed_at', 'sent_at'];

    protected $hidden = ['chat_id', 'message_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => NoticeKind::class,
            'user_id' => 'integer',
            'chat_id' => 'integer',
            'message_id' => 'integer',
            'claimed_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
        ];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(max(1, Config::integer('owner.notices.retention_days'))));
    }
}
