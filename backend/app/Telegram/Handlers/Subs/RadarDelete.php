<?php

namespace App\Telegram\Handlers\Subs;

use App\Enums\Personal\FoundTrigger;
use App\Models\Radar;
use App\Services\Radar\FoundAskPolicy;
use App\Services\Radar\RadarService;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Handlers\FoundPoll;
use App\Telegram\Handlers\SubsCommand;
use App\Telegram\Keyboards\ConfirmKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RadarScreenText;
use App\Telegram\Rendering\RadarTitle;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * `🗑 Удалить` of the radar card (WP-55; BOT-068, BTN-057 … BTN-059, TXT-BOT-061, TXT-BOT-067, BR-BOT-068).
 *
 * - `dl`: the card becomes `Удалить радар «<название>»?` with `🗑 Да, удалить` (style `danger`) · `✖️ Отмена`;
 *   silent. `dln`: the card again, the radar intact; silent.
 * - `dly`: `RadarService::delete()` (the service itself is never refused by the radar switch of DEC-51), the toast
 *   TXT-BOT-067, the message becomes the list or the empty state, then — only after a delete that happened and when
 *   `FoundAskPolicy::shouldAsk('delete')` says yes — the poll «Нашли жильё?» with the trigger `delete`.
 * - A second confirm (a double tap, an old copy) finds no radar — `SubsCommand` passes null for a key the actor has no
 *   radar under, deleted or never his — and answers the same toast and the current list: nothing is deleted, nothing
 *   asked. A radar deleted between the lookup and the write (`ModelNotFoundException`) answers the same.
 * - Decided once per ledger row (`RadarRowMemo`): a retry of the deleting row — the radar already gone — answers the
 *   toast, the list and the poll it decided, and asks the policy nothing.
 * - The switch: `sb` carries the radar mark of the router (as the specification registers it), so while
 *   `RADAR_CREATION_ENABLED` is off every `sb` press — the delete included — answers «скоро» and reaches no handler;
 *   a radar is then deleted only through the API (`DELETE /api/v1/radars/{id}`, which the switch does not guard).
 * - The confirmation counts against the radar-write bucket shared with the API (`RadarWriteLimit`, SEC-REQ-027);
 *   `dl` and `dln` are views and are not counted.
 */
final readonly class RadarDelete
{
    public function __construct(private RadarService $radars, private FoundAskPolicy $policy) {}

    /** @return list<Reply> */
    public function handle(BotContext $ctx, Radar $radar, string $op): array
    {
        if ($op === 'dln') {
            return [new SilentAnswer, SubsCommand::card($ctx, $radar)];
        }

        $locale = $ctx->locale;
        $text = RadarScreenText::text('subs.delete_confirm', $locale, ['title' => RadarTitle::of($radar, $locale)]);
        $keyboard = ConfirmKeyboard::for(
            BotText::plain('subs.buttons.delete_yes', [], $locale),
            CallbackCodec::encode('sb', $radar->id, 'dly'),
            BotText::plain('subs.buttons.delete_cancel', [], $locale),
            CallbackCodec::encode('sb', $radar->id, 'dln'),
            danger: true,
        );

        return [new SilentAnswer, new EditMessage($text, $keyboard)];
    }

    /**
     * `🗑 Да, удалить`, for the actor's radar or null when he has none under the pressed key.
     *
     * @return list<Reply>
     */
    public function confirmed(BotContext $ctx, ?Radar $radar): array
    {
        $memo = RadarRowMemo::get($ctx);

        if ($memo === null || ($memo['op'] ?? null) !== 'dly') {
            $memo = ['op' => 'dly', 'ask' => $radar !== null && $this->delete($ctx, $radar) && $this->policy->shouldAsk($ctx->user, FoundTrigger::Delete->value)];
            RadarRowMemo::put($ctx, $memo);
        }

        return [
            new Toast(BotText::plain('subs.deleted', [], $ctx->locale)),
            SubsCommand::list($ctx, edit: true),
            ...FoundPoll::maybeSend($ctx, FoundTrigger::Delete, ($memo['ask'] ?? false) === true),
        ];
    }

    /** Deletes the radar; false when it was gone already. */
    private function delete(BotContext $ctx, Radar $radar): bool
    {
        try {
            $this->radars->delete($ctx->user, $radar);
        } catch (ModelNotFoundException) {
            return false;
        }

        app(BotEvents::class)->radar($ctx->user, 'bot_radar_deleted', $radar, 'subs');

        return true;
    }
}
