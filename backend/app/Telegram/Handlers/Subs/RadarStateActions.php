<?php

namespace App\Telegram\Handlers\Subs;

use App\Enums\Personal\FoundTrigger;
use App\Enums\RadarMode;
use App\Exceptions\Radar\NoChat;
use App\Exceptions\Radar\RadarLimit;
use App\Exceptions\Radar\RadarsDisabled;
use App\Jobs\Telegram\SendStarterList;
use App\Models\Radar;
use App\Services\Radar\FoundAskPolicy;
use App\Services\Radar\RadarService;
use App\Support\Telegram\BotRadarWrite;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Handlers\FoundPoll;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Handlers\SubsCommand;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Alert;
use App\Telegram\Replies\QueueJob;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Pause, resume and the delivery mode of the radar card (WP-55; BTN-050 … BTN-053, TXT-BOT-062 … TXT-BOT-065):
 * `k1:sb:<radar>:ps`, `on`, `dg`, `in`, each through `RadarService` inside `BotRadarWrite::run()` (so the listener of
 * WP-54 does not queue a second list), the card drawn again from the radar as stored.
 *
 * - `ps`: `setActive(false)`; toast TXT-BOT-062; then the poll as a new message when the pause changed something and
 *   `FoundAskPolicy::shouldAsk(pause)` says yes — asked once per pause, after the write (BR-BOT-067). A pause on an old
 *   card of a paused radar answers the same toast and asks nothing.
 * - `on`: `setActive(true)`; with unseen matches (the `Starter` of the resume) the toast `subs.resumed_found` with
 *   their count and the job `SendStarterList` of WP-54 with those numbers (no tip), which records them as delivered
 *   (BR-API-089); else TXT-BOT-063. Beyond the limit: the alert `radar.limit_reached` (or `radar.limit_total`), the
 *   radar stays paused.
 * - `dg`, `in`: `setMode()`; toast TXT-BOT-064 or TXT-BOT-065. A mode change never changes `active`; a pause never
 *   changes the mode; a press whose target state holds answers the same toast and writes nothing (SEC-REQ-015).
 *
 * Decided once per ledger row (`RadarRowMemo`): a retry rebuilds the same replies and writes nothing; a retry of an
 * older row after a newer press on the radar re-draws the card silently. While radars are off the router answers
 * «скоро» first; a switch that turns off meanwhile answers the toast `radar.soon`.
 */
final readonly class RadarStateActions
{
    public function __construct(private RadarService $radars, private FoundAskPolicy $policy) {}

    /** @return list<Reply> */
    public function handle(BotContext $ctx, Radar $radar, string $op): array
    {
        $memo = RadarRowMemo::get($ctx);

        if ($memo !== null && ($memo['op'] ?? null) === $op && ($memo['radar'] ?? null) === $radar->id) {
            return $this->replies($ctx, $radar, $memo);
        }

        if (RadarRowMemo::superseded($ctx, $radar->id)) {
            return [new SilentAnswer, SubsCommand::card($ctx, $radar)];
        }

        try {
            $memo = ['op' => $op, 'radar' => $radar->id, ...$this->write($ctx, $radar, $op)];
        } catch (ModelNotFoundException) {
            return StaleCallbackHandler::replies($ctx->locale);
        } catch (RadarsDisabled) {
            $memo = ['op' => $op, 'radar' => $radar->id, 'refused' => 'radar.soon'];
        } catch (RadarLimit $limit) {
            $memo = ['op' => $op, 'radar' => $radar->id, 'refused' => $limit->total ? 'radar.limit_total' : 'radar.limit_reached', 'limit' => $limit->limit];
        } catch (NoChat) {
            $memo = ['op' => $op, 'radar' => $radar->id, 'refused' => 'common.error'];
        }

        RadarRowMemo::put($ctx, $memo);

        return $this->replies($ctx, $radar, $memo);
    }

    /**
     * The write of the operation and what its replies need.
     *
     * @return array<string, mixed>
     */
    private function write(BotContext $ctx, Radar $radar, string $op): array
    {
        $user = $ctx->user;

        if ($op === 'ps' || $op === 'on') {
            $active = $op === 'on';
            $mutation = BotRadarWrite::run(fn () => $this->radars->setActive($user, $radar, $active));
            $event = $mutation->changed ? ($active ? 'bot_radar_resumed' : 'bot_radar_paused') : null;
            $saved = $mutation->radar;
            $memo = $active
                ? ['numbers' => $mutation->changed ? $mutation->starter->numbers : []]
                : ['ask' => $mutation->changed && $this->policy->shouldAsk($user, FoundTrigger::Pause->value)];
        } else {
            $saved = BotRadarWrite::run(fn () => $this->radars->setMode($user, $radar, $op === 'dg' ? RadarMode::Digest : RadarMode::Instant));
            $event = $saved->wasChanged('mode') ? 'bot_radar_updated' : null;
            $memo = [];
        }

        if ($event !== null) {
            app(BotEvents::class)->radar($user, $event, $saved, 'subs');
        }

        return $memo;
    }

    /**
     * The replies of a decided press, from its memo; the card is drawn from the radar as stored now.
     *
     * @param  array<string, mixed>  $memo
     * @return list<Reply>
     */
    private function replies(BotContext $ctx, Radar $radar, array $memo): array
    {
        $locale = $ctx->locale;
        $refused = $memo['refused'] ?? null;

        if (is_string($refused)) {
            return $refused === 'radar.soon' || $refused === 'common.error'
                ? [new Toast(BotText::plain($refused, [], $locale))]
                : [new Alert(BotText::plain($refused, ['n' => (string) (is_int($memo['limit'] ?? null) ? $memo['limit'] : 0)], $locale))];
        }

        $current = $ctx->user->radars()->find($radar->id) ?? $radar;
        $card = SubsCommand::card($ctx, $current);

        return match ($memo['op']) {
            'ps' => [new Toast(BotText::plain('subs.paused', [], $locale)), $card, ...FoundPoll::maybeSend($ctx, FoundTrigger::Pause, ($memo['ask'] ?? false) === true)],
            'on' => $this->resumed($ctx, $current, $card, $memo),
            'dg' => [new Toast(BotText::plain('subs.mode_digest', [], $locale)), $card],
            default => [new Toast(BotText::plain('subs.mode_instant', [], $locale)), $card],
        };
    }

    /**
     * @param  array<string, mixed>  $memo
     * @return list<Reply>
     */
    private function resumed(BotContext $ctx, Radar $radar, Reply $card, array $memo): array
    {
        $numbers = array_values(array_filter(is_array($memo['numbers'] ?? null) ? $memo['numbers'] : [], is_int(...)));

        if ($numbers === []) {
            return [new Toast(BotText::plain('subs.resumed', [], $ctx->locale)), $card];
        }

        return [
            new Toast(BotText::choice('subs.resumed_found', count($numbers), [], $ctx->locale)),
            $card,
            new QueueJob(new SendStarterList($ctx->user->id, $radar->id, $numbers, false)),
        ];
    }
}
