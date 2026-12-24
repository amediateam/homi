<?php

namespace App\Models;

use App\Services\Ads\MetaAds;
use Carbon\CarbonImmutable;
use Database\Factories\AdClickFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Random\Randomizer;

/**
 * A click on a Meta ad's link `GET /go/{code}` (WP-63, DEC-122), written only by `AdGoController` and, once its link
 * starts the bot, linked to the user by `AdAttribution`. The `fbclid`, the address, the browser and the token are
 * personal data: never logged, never in an array or JSON form of the row. Kept `MetaAds::retentionDays()` days, then
 * deleted by the hourly `model:prune` whatever the switch says; a linked row goes with the user's erasure.
 *
 * @property int $id
 * @property string $token
 * @property string $event_key
 * @property string $campaign
 * @property string $fbclid
 * @property string $ip
 * @property string $user_agent
 * @property CarbonImmutable $clicked_at
 * @property int|null $user_id
 * @property CarbonImmutable|null $start_sent_at
 * @property CarbonImmutable|null $radar_sent_at
 * @property-read User|null $user
 */
class AdClick extends Model
{
    /** @use HasFactory<AdClickFactory> */
    use HasFactory, MassPrunable;

    private const string KEY_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    public $timestamps = false;

    /** No `user_id` and no sent time: only `AdAttribution` writes them, by conditional updates. */
    protected $fillable = ['token', 'event_key', 'campaign', 'fbclid', 'ip', 'user_agent', 'clicked_at'];

    protected $hidden = ['token', 'event_key', 'fbclid', 'ip', 'user_agent'];

    /** A new `token` or `event_key`: 16 characters of `[a-z0-9]` from the system's secure random source. */
    public static function randomKey(): string
    {
        return (new Randomizer)->getBytesFromString(self::KEY_ALPHABET, 16);
    }

    /**
     * The clicks still within the retention, whether or not the hourly purge has run.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeRetained(Builder $query): Builder
    {
        return $query->where('clicked_at', '>', now()->subDays(app(MetaAds::class)->retentionDays()));
    }

    /**
     * The clicks a start of the bot may still link to an account (`meta_ads.link_days`), a part of the retained ones.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeLinkable(Builder $query): Builder
    {
        return $query->where('clicked_at', '>', now()->subDays(app(MetaAds::class)->linkDays()));
    }

    /**
     * Rows older than the retention are deleted by `model:prune` (hourly, routes/console.php).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('clicked_at', '<=', now()->subDays(app(MetaAds::class)->retentionDays()));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'clicked_at' => 'immutable_datetime',
            'start_sent_at' => 'immutable_datetime',
            'radar_sent_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
