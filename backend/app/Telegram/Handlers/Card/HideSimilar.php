<?php

namespace App\Telegram\Handlers\Card;

use App\Enums\Radar\HideRuleKind;
use App\Exceptions\Radar\RadarsDisabled;
use App\Models\Radar;
use App\Services\Radar\RadarHideRuleService;
use App\Services\Radar\RadarWriteLimit;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\ListingCardKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\CardVariant;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Rendering\ListingCardRenderer;
use App\Telegram\Rendering\RadarTitle;
use App\Telegram\Replies\EditKeyboard;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * `Скрыть похожие` and its submenu (WP-53, section 8; BOT-061, BTN-044 … BTN-048). Only the pressed copy's keyboard
 * changes; the card text stays.
 *
 * - `hs` → toast TXT-BOT-051 and the `HideSubmenu`: channel, district (when the card has one), realtor (an author of
 *   kind `phone` while WP-45 accepts author rules, `radar.author_hide_rules`), cancel.
 * - `hx` → the card keyboard back (the variant from the server state), silent.
 * - `hc` / `hd` / `ha` [`:<radar>`] → a rule of that kind; a button the card cannot have (no channel, no district, the
 *   realtor row hidden) and a radar key that is not the actor's (another user's, deleted since the choice) are answered
 *   with the outdated alert and the card keyboard back, so the copy keeps its buttons — so is a radar deleted between
 *   the choice and the store (security review F4) and any hide press on a copy in the `Rented` variant, which has no
 *   hide button; a radar key that is not a ULID never reaches here (`CardCallback`). While radars are switched off (`radar.creation_enabled`, DEC-51) no rule can be
 *   stored: `card.hide.no_radar`. Otherwise `HideRuleTarget` names the radar: none → `card.hide.no_radar`; several →
 *   `card.hide.which_radar` and the `RadarChoice` keyboard (titles `RadarTitle`); a radar → the rule through
 *   `RadarHideRuleService::storeFromListing()` of WP-45, which reads the target from `listing_refs` (never from callback
 *   data, SEC-REQ-011) and is idempotent; stored → TXT-BOT-052; nothing to store (no target filed) → silent. The card
 *   keyboard comes back in each final case. A stored outcome is kept with the ledger row (`CardRowMemo`). Storing a
 *   rule is a radar write (`RadarWriteLimit`, SEC-REQ-027, WP-55), counted once its radar is named: over the bucket
 *   the toast `common.slow_down`, no rule, the submenu kept; the submenu's own presses are not counted.
 *
 * `bot.hide_rules.scope` = `user` (DEV-034) is not built: WP-45 has no user-wide rules.
 */
final readonly class HideSimilar implements CardOperation
{
    /** @var array<string, HideRuleKind> */
    private const array KINDS = ['hc' => HideRuleKind::Channel, 'hd' => HideRuleKind::District, 'ha' => HideRuleKind::Author];

    public function __construct(private RadarHideRuleService $rules, private ListingCardRenderer $renderer) {}

    /** Whether the submenu offers `👤 Этого риелтора` for the card. */
    public static function realtorAllowed(ListingCardData $card): bool
    {
        return $card->authorKind === 'phone' && Config::boolean('radar.author_hide_rules', false);
    }

    public function run(BotContext $ctx, ListingCardData $card, string $op, ?string $value): array
    {
        $locale = $ctx->locale;

        if (CardVariant::of($card) === CardVariant::Rented) {
            return $this->outdated($ctx, $card);
        }

        if ($op === 'hs') {
            return [new Toast(BotText::plain('card.hide.prompt', [], $locale)), new EditKeyboard(ListingCardKeyboard::hideSubmenu($card, self::realtorAllowed($card)))];
        }

        if ($op === 'hx') {
            return [new SilentAnswer, new EditKeyboard($this->cardKeyboard($ctx, $card))];
        }

        $kind = self::KINDS[$op];

        if (! $this->offered($card, $kind)) {
            return $this->outdated($ctx, $card);
        }

        $outcome = CardRowMemo::get($ctx);

        if ($outcome === null) {
            $target = Config::boolean('radar.creation_enabled', false) ? HideRuleTarget::resolve($ctx, $card, $value) : null;

            if ($target === false) {
                return $this->outdated($ctx, $card);
            }

            if ($target instanceof HideTargetChoice) {
                return [
                    new Toast(BotText::plain('card.hide.which_radar', [], $locale)),
                    new EditKeyboard(ListingCardKeyboard::radarChoice($card, self::opOf($kind), RadarTitle::many($target->radars, $locale))),
                ];
            }

            if ($target instanceof Radar && ! RadarWriteLimit::attempt($ctx->user)) {
                return [new Toast(BotText::plain('common.slow_down', [], $locale))];
            }

            $outcome = $target instanceof Radar ? $this->store($ctx, $card, $kind, $target) : 'no_radar';

            if ($outcome === 'gone') {
                return $this->outdated($ctx, $card);
            }

            CardRowMemo::put($ctx, $outcome);
        }

        $answer = match ($outcome) {
            'saved' => new Toast(BotText::plain('card.hide.saved', [], $locale)),
            'no_radar' => new Toast(BotText::plain('card.hide.no_radar', [], $locale)),
            default => new SilentAnswer,
        };

        return [$answer, new EditKeyboard($this->cardKeyboard($ctx, $card))];
    }

    /** @return 'saved'|'nothing'|'no_radar'|'gone' */
    private function store(BotContext $ctx, ListingCardData $card, HideRuleKind $kind, Radar $radar): string
    {
        try {
            $stored = $this->rules->storeFromListing($ctx->user, $card->number, $kind, $radar);
        } catch (RadarsDisabled) {
            return 'no_radar';
        } catch (ModelNotFoundException) {
            return 'gone';
        }

        if ($stored === null) {
            Log::info('bot.card.hide_rule_without_target', ['update_id' => $ctx->updateId, 'kind' => $kind->value]);

            return 'nothing';
        }

        if ($stored) {
            app(BotEvents::class)->add($ctx->user, 'bot_card_action', ['op' => 'hide_'.$kind->value]);
        }

        return 'saved';
    }

    /**
     * The outdated alert with the card keyboard back: the button came from a submenu or radar choice the bot drew, so
     * the copy keeps its buttons instead of losing them all.
     *
     * @return list<Reply>
     */
    private function outdated(BotContext $ctx, ListingCardData $card): array
    {
        return [...StaleCallbackHandler::replies($ctx->locale, removeKeyboard: false), new EditKeyboard($this->cardKeyboard($ctx, $card))];
    }

    /** @return 'hc'|'hd'|'ha' */
    private static function opOf(HideRuleKind $kind): string
    {
        return match ($kind) {
            HideRuleKind::Channel => 'hc',
            HideRuleKind::District => 'hd',
            HideRuleKind::Author => 'ha',
        };
    }

    private function offered(ListingCardData $card, HideRuleKind $kind): bool
    {
        return match ($kind) {
            HideRuleKind::Channel => $card->sourceChannel !== null,
            HideRuleKind::District => $card->districtName !== null && $card->districtCode !== null,
            HideRuleKind::Author => self::realtorAllowed($card),
        };
    }

    private function cardKeyboard(BotContext $ctx, ListingCardData $card): ?InlineKeyboard
    {
        return $this->renderer->renderAs($card, $ctx->update->callbackMessageIsPhoto())->keyboard;
    }
}
