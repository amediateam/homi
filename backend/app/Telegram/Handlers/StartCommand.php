<?php

namespace App\Telegram\Handlers;

use App\Services\Telegram\AttributionRecorder;
use App\Telegram\DeepLinks\StartPayloadParser;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Rendering\WelcomeRenderer;
use App\Telegram\Replies\SendSticker;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;

/**
 * `/start` (WP-52, sections 1–3; BOT-012, BOT-027 … BOT-034): the sticker `welcome` (skipped while no asset is
 * configured) and the welcome of the user's language; a repeated `/start` sends both again and resets nothing —
 * radars, favourites, settings and an open conversation stay (BR-BOT-011). The router has marked the chat `active`
 * before this runs. A payload is parsed strictly and stored (`AttributionRecorder`, once per ledger row); one with a
 * listing number gets the hand-off as a third message (`ListingHandoff`; `l_<n>` only while `bot.dev037` is on), whose
 * channel and post then fill the stored row. Every payload gets the ordinary welcome.
 */
final readonly class StartCommand implements CommandHandler
{
    public function __construct(
        private WelcomeRenderer $welcome,
        private AttributionRecorder $attribution,
        private ListingHandoff $handoff,
    ) {}

    public function handle(BotContext $ctx, string $payload): array
    {
        $replies = [new SendSticker('welcome'), $this->welcome->message($ctx->user, $ctx->locale)];

        if ($payload === '') {
            return $replies;
        }

        $parsed = StartPayloadParser::parse($payload);
        $row = $this->attribution->record($ctx->user, $parsed, ledgerRowId: $ctx->ledgerRowId);
        $number = $parsed->handoffNumber(Config::boolean('bot.dev037', false));

        if ($number === null) {
            return $replies;
        }

        $handoff = $this->handoff->for($ctx->user, $ctx->locale, $number);

        if ($row !== null && $handoff['source'] !== null) {
            $this->attribution->attachSource($row, $handoff['source']->channel, $handoff['source']->postId);
        }

        return $handoff['message'] === null ? $replies : [...$replies, $handoff['message']];
    }
}
