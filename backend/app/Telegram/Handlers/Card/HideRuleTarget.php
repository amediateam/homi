<?php

namespace App\Telegram\Handlers\Card;

use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Updates\BotContext;

/**
 * The radar a «Скрыть похожие» rule goes into (WP-53, "Hide-rule target"; `bot.hide_rules.scope` = `radar`, BR-BOT-063,
 * LB-BOT-025 — the bot never guesses):
 *
 * 1. a radar key in the callback (a radar title was pressed) → that radar of the actor; any other key → `false` (the
 *    caller answers the stale-button alert);
 * 2. otherwise the delivered-card log row of the pressed copy (chat, message, number) names a radar of the actor that
 *    still exists → it;
 * 3. otherwise the actor's radars, active or paused: none → `null`; one → it; several → `HideTargetChoice`, newest first.
 *
 * Every radar is read through the actor's own relation, so a radar of another user is never taken.
 */
final class HideRuleTarget
{
    public static function resolve(BotContext $ctx, ListingCardData $card, ?string $radarKey): Radar|HideTargetChoice|false|null
    {
        $radars = $ctx->user->radars();

        if ($radarKey !== null) {
            return $radars->whereKey($radarKey)->first() ?? false;
        }

        $logged = BotListingMessage::query()
            ->where('user_id', $ctx->user->id)
            ->where('chat_id', $ctx->chatId)
            ->where('message_id', $ctx->messageId)
            ->where('listing_number', $card->number)
            ->whereNotNull('radar_id')
            ->value('radar_id');

        if (is_string($logged) && ($radar = $ctx->user->radars()->whereKey($logged)->first()) instanceof Radar) {
            return $radar;
        }

        $all = $ctx->user->radars()->orderByDesc('created_at')->orderByDesc('id')->get()->all();

        return match (count($all)) {
            0 => null,
            1 => $all[0],
            default => new HideTargetChoice(array_values($all)),
        };
    }
}
