<?php

namespace App\Telegram\Handlers;

use App\Enums\Telegram\StartPayloadKind;
use App\Http\Middleware\EnsureOwnerCabinetEnabled;
use App\Models\UserAttribution;
use App\Services\Ads\AdAttribution;
use App\Services\Telegram\AttributionRecorder;
use App\Services\Telegram\BotCommandList;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\DeepLinks\StartPayloadParser;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Handlers\Owner\OwnerNewStart;
use App\Telegram\Handlers\Owner\OwnerPhoneStart;
use App\Telegram\Rendering\WelcomeRenderer;
use App\Telegram\Replies\SendSticker;
use App\Telegram\Updates\BotContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * `/start` (WP-52, sections 1–3; BOT-012, BOT-027 … BOT-034): the sticker `welcome` (skipped while no asset is
 * configured) and the welcome of the user's language; a repeated `/start` sends both again and resets nothing —
 * radars, favourites, settings and an open conversation stay (BR-BOT-011). The router has marked the chat `active`
 * before this runs; the chat's command menu follows the user's language (`BotCommandList::syncChat()`, section 4 row
 * 6 — a menu version that changed, or a language chosen in the Mini App before the bot was started). A payload is
 * parsed strictly and stored (`AttributionRecorder`, once per ledger row); one with a
 * listing number gets the hand-off as a third message (`ListingHandoff`; `l_<n>` only while `bot.dev037` is on), whose
 * channel and post then fill the stored row — at most `bot.limits.handoff_per_minute` and `handoff_per_day` a user,
 * past which `/start` sends the welcome only. Every payload gets the ordinary welcome; an attribution write that fails
 * in the database is logged by class and skipped. A payload with the click of a Meta ad hands it to
 * `AdAttribution::botStarted()` once the attribution is recorded (WP-63); it decides alone whether the start counts, and
 * a failure of it never reaches `/start`.
 */
final readonly class StartCommand implements CommandHandler
{
    public function __construct(
        private WelcomeRenderer $welcome,
        private AttributionRecorder $attribution,
        private ListingHandoff $handoff,
        private BotCommandList $commands,
        private OwnerNewStart $ownerNew,
        private OwnerPhoneStart $ownerPhone,
        private AdAttribution $ads,
    ) {}

    public function handle(BotContext $ctx, string $payload): array
    {
        $parsed = $payload === '' ? null : StartPayloadParser::parse($payload);
        app(BotEvents::class)->add($ctx->user, 'bot_started', [
            'source' => $parsed?->kind->value ?? 'none',
            'has_tag' => $parsed?->tag === null ? 'no' : 'yes',
            'has_visit' => $parsed?->visitId === null ? 'no' : 'yes',
            'has_listing' => $parsed?->listingNumber === null ? 'no' : 'yes',
        ]);
        $row = $parsed === null ? null : $this->safely(fn (): ?UserAttribution => $this->attribution->record($ctx->user, $parsed, ledgerRowId: $ctx->ledgerRowId));

        if ($parsed?->clickToken !== null) {
            $this->ads->botStarted($ctx->user, $parsed->clickToken);
        }

        $this->commands->syncChat($ctx->user);
        $replies = [new SendSticker('welcome'), $this->welcome->message($ctx->user, $ctx->locale)];

        if ($parsed === null) {
            return $replies;
        }

        if (Config::boolean('owner.enabled') && EnsureOwnerCabinetEnabled::allowed($ctx->user)) {
            $replies = match ($parsed->kind) {
                StartPayloadKind::OwnerNew => [...$replies, $this->ownerNew->reply($ctx)],
                StartPayloadKind::OwnerPhone => [...$replies, ...$this->ownerPhone->replies($ctx)],
                default => $replies,
            };
        }

        $number = $parsed->handoffNumber(Config::boolean('bot.dev037', false));

        if ($number === null || ! $this->handoff->allows($ctx->user, $ctx->ledgerRowId)) {
            return $replies;
        }

        $handoff = $this->handoff->for($ctx->user, $ctx->locale, $number);

        if ($row !== null && $handoff['source'] !== null) {
            $source = $handoff['source'];
            $this->safely(fn (): UserAttribution => $this->attribution->attachSource($row, $source->channel, $source->postId));
        }

        return $handoff['message'] === null ? $replies : [...$replies, $handoff['message']];
    }

    /**
     * An attribution write that fails in the database never fails `/start`: the class is logged (no payload, no
     * message), and the welcome goes on.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T|null
     */
    private function safely(Closure $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $e) {
            Log::warning('bot.attribution.write_failed', ['class' => $e::class]);

            return null;
        }
    }
}
