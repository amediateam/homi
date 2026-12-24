<?php

namespace App\Services\Ads;

use App\Models\AdClick;
use App\Models\Radar;
use App\Models\User;
use App\Services\Owner\PersonalWrites;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The two moments HOMI tells Meta about (WP-63, DEC-122): the first start of the bot through an ad link, and the user's
 * first radar. Nothing happens while Meta ads are off. Each runs in its own transaction (a savepoint inside another)
 * under a lock of the user's row — the lock order of the erasure — and claims the click by a conditional update, so two
 * calls at once never queue an event twice; the event is queued after the commit. A failure is reported without the
 * click's data and never reaches the caller: the event is then lost, not repeated.
 */
final class AdAttribution
{
    public function __construct(private readonly MetaAds $ads, private readonly MetaConversions $conversions) {}

    /**
     * The user started the bot with a click's token: the click, not older than `meta_ads.link_days` and of no user,
     * becomes the user's. `MetaEvent::Start` is queued only when no other click HOMI holds of the user has it: a second click links
     * without an event. An unknown or used token, or one past those days, changes nothing.
     */
    public function botStarted(User $user, #[\SensitiveParameter] string $clickToken): void
    {
        $this->claim($user, MetaEvent::Start, function () use ($user, $clickToken): ?AdClick {
            $first = AdClick::query()->where('user_id', $user->id)->whereNotNull('start_sent_at')->doesntExist();
            $linked = AdClick::query()->linkable()->where('token', $clickToken)->whereNull('user_id')
                ->update(['user_id' => $user->id, 'start_sent_at' => $first ? now() : null]);

            return $linked === 1 && $first ? AdClick::query()->where('token', $clickToken)->first() : null;
        });
    }

    /**
     * The user saved a new radar (called after its commit): `MetaEvent::Radar` is queued for the user's latest click
     * within the retention, when the radar is the only one and no click HOMI holds of the user has the event: deleting
     * the radar and clicking again tells Meta of no second "first radar".
     */
    public function radarCreated(User $user): void
    {
        $this->claim($user, MetaEvent::Radar, function () use ($user): ?AdClick {
            if (Radar::query()->where('user_id', $user->id)->count() !== 1
                || AdClick::query()->where('user_id', $user->id)->whereNotNull('radar_sent_at')->exists()) {
                return null;
            }

            $click = AdClick::query()->retained()->where('user_id', $user->id)->whereNull('radar_sent_at')->latest('clicked_at')->latest('id')->first();
            $claimed = $click === null ? 0 : AdClick::query()->whereKey($click->id)->whereNull('radar_sent_at')->update(['radar_sent_at' => now()]);

            return $claimed === 1 ? $click : null;
        });
    }

    /**
     * Runs the claim under the user's lock and queues the event of the click it answers; nothing for a user who is gone.
     *
     * @param  Closure(): ?AdClick  $claim
     */
    private function claim(User $user, MetaEvent $event, Closure $claim): void
    {
        try {
            if (! $this->ads->enabled()) {
                return;
            }

            $click = DB::transaction(fn (): ?AdClick => PersonalWrites::run(
                fn (): ?AdClick => User::query()->whereKey($user->id)->lockForUpdate()->value('id') === null ? null : $claim(),
            ));

            if ($click !== null) {
                $this->conversions->queue($click, $event);
            }
        } catch (Throwable $failure) {
            report($failure);
        }
    }
}
