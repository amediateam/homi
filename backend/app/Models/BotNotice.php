<?php

namespace App\Models;

use App\Enums\NoticeKind;
use App\Enums\RedactionCause;
use Carbon\CarbonImmutable;
use Database\Factories\BotNoticeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;

/**
 * @property string $id
 * @property NoticeKind $kind
 * @property string $subject
 * @property string $occasion
 * @property int|null $user_id
 * @property string $status
 * @property string|null $fail_reason
 * @property int|null $chat_id
 * @property bool $is_photo
 * @property int|null $message_id
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $sent_at
 * @property RedactionCause|null $redaction_cause
 * @property CarbonImmutable|null $redaction_started_at
 * @property CarbonImmutable|null $redacted_at
 */
class BotNotice extends Model
{
    /** @use HasFactory<BotNoticeFactory> */
    use HasFactory, HasUlids, MassPrunable;

    public const string ERASING = 'erasing';

    protected $fillable = [
        'kind', 'subject', 'occasion', 'user_id', 'status', 'fail_reason', 'chat_id', 'message_id', 'claimed_at', 'sent_at',
        'redaction_cause', 'redaction_started_at', 'redacted_at', 'is_photo',
    ];

    protected $hidden = ['chat_id', 'message_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => NoticeKind::class,
            'user_id' => 'integer',
            'chat_id' => 'integer',
            'message_id' => 'integer',
            'is_photo' => 'boolean',
            'claimed_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'redaction_cause' => RedactionCause::class,
            'redaction_started_at' => 'immutable_datetime',
            'redacted_at' => 'immutable_datetime',
        ];
    }

    /**
     * The internal user id the Telegram pacer reserves for this row's chat. A tombstone whose user was erased has none
     * (P18) and shares the key `0`; it is never a chat id.
     */
    public function pacingKey(): int
    {
        return $this->user_id ?? 0;
    }

    /**
     * Retention (N10, P5, P19): a row whose redaction started and did not land is never pruned here; only
     * `notices:sweep-erasing` gives it up after 30 days (P20).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $request = ContactRequest::query()->whereColumn('contact_requests.id', 'bot_notices.subject');

        return static::query()->where('status', '!=', self::ERASING)
            ->where(fn (Builder $redaction): Builder => $redaction->whereNull('redaction_started_at')->orWhereNotNull('redacted_at'))
            ->where(fn (Builder $notices): Builder => $notices
                ->where(fn (Builder $others): Builder => $others->where('kind', '!=', NoticeKind::RequestNew)
                    ->where('created_at', '<', now()->subDays(max(1, Config::integer('owner.notices.retention_days'))))
                    ->where(fn (Builder $retained): Builder => $retained->whereNotIn('kind', NoticeKind::MODERATION)
                        ->orWhereNotExists(OwnerListing::query()->whereColumn('owner_listings.id', 'bot_notices.subject')->whereNull('purged_at'))))
                ->orWhere(fn (Builder $ownerCopies): Builder => $ownerCopies->where('kind', NoticeKind::RequestNew)
                    ->where(fn (Builder $retained): Builder => $retained->whereNotExists(clone $request)
                        ->orWhereExists($request->where('texts_erased_at', '<=', now()->subDays(7))))));
    }
}
