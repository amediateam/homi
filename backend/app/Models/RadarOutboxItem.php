<?php

namespace App\Models;

use App\Enums\Delivery\OutboxKind;
use Carbon\CarbonImmutable;
use Database\Factories\RadarOutboxItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Config;

/**
 * A row of the radar outbox (WP-46): written by `App\Services\Delivery\DeliveryPlanner` and
 * `App\Services\Delivery\DatabaseRadarOutbox`, one per user and listing. The sender sees it as the readonly
 * `App\Services\Delivery\OutboxItem`.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $radar_id
 * @property int $listing_number
 * @property string|null $source_channel
 * @property int|null $source_post_id
 * @property OutboxKind $kind
 * @property CarbonImmutable $matched_at
 * @property CarbonImmutable $release_at
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $sending_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $failed_at
 * @property string|null $fail_reason
 * @property int $attempts
 * @property int $author_checks
 * @property-read User $user
 */
class RadarOutboxItem extends Model
{
    /** @use HasFactory<RadarOutboxItemFactory> */
    use HasFactory;

    protected $table = 'radar_outbox';

    public $timestamps = false;

    /** No `user_id`: the planner inserts its rows with the user explicitly. */
    protected $fillable = [
        'radar_id', 'listing_number', 'source_channel', 'source_post_id', 'kind', 'matched_at', 'release_at', 'claimed_at',
        'sending_at', 'sent_at', 'failed_at', 'fail_reason', 'attempts', 'author_checks',
    ];

    /**
     * The column defaults, so a new instance reads as the row it becomes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'attempts' => 0,
        'author_checks' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'listing_number' => 'integer',
            'source_post_id' => 'integer',
            'kind' => OutboxKind::class,
            'matched_at' => 'datetime',
            'release_at' => 'datetime',
            'claimed_at' => 'datetime',
            'sending_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
            'attempts' => 'integer',
            'author_checks' => 'integer',
        ];
    }

    /**
     * Only rows still to send: neither sent nor failed, and not held by a claim younger than `delivery.claim_timeout`
     * at the moment — a claim older than that is the claim of a run that died, and counts as none.
     *
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query, CarbonImmutable $now): void
    {
        $query->whereNull('sent_at')->whereNull('failed_at')->where(function (Builder $claims) use ($now): void {
            $claims->whereNull('claimed_at')->orWhere('claimed_at', '<=', self::staleBefore($now));
        });
    }

    /**
     * The rows a lifecycle listener drops (a paused or deleted radar, an unreachable chat): every row not sent, failed
     * ones too, except one held by a claim younger than `delivery.claim_timeout` — that send is under way and marks its
     * own row; a row it backs off finds its radar gone or paused at its next claim and fails as `ineligible`.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUnsent(Builder $query, CarbonImmutable $now): void
    {
        $query->whereNull('sent_at')->where(function (Builder $claims) use ($now): void {
            $claims->whereNull('claimed_at')->orWhere('claimed_at', '<=', self::staleBefore($now));
        });
    }

    /** Whether the row holds a claim younger than `delivery.claim_timeout` at the moment. */
    public function isFreshlyClaimed(CarbonImmutable $now): bool
    {
        return $this->claimed_at !== null && $this->claimed_at->greaterThan(self::staleBefore($now));
    }

    /** The moment at or before which a claim has gone stale. */
    private static function staleBefore(CarbonImmutable $now): CarbonImmutable
    {
        return $now->utc()->subSeconds(Config::integer('delivery.claim_timeout'));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
