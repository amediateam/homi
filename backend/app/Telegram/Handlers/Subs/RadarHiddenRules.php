<?php

namespace App\Telegram\Handlers\Subs;

use App\Exceptions\Radar\RadarsDisabled;
use App\Models\Radar;
use App\Models\RadarHideRule;
use App\Services\Radar\RadarHideRuleService;
use App\Services\Radar\RadarService;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Handlers\SubsCommand;
use App\Telegram\Keyboards\ConfirmKeyboard;
use App\Telegram\Keyboards\HiddenRulesKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RadarCardRenderer;
use App\Telegram\Rendering\RadarScreenText;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Config;

/**
 * «Показать скрытое» of the radar card (WP-55; BTN-054, TXT-BOT-066, BR-BOT-063).
 *
 * - Legacy (`bot.dev033` off): `ra` removes every hide rule of the radar at once, without a question
 *   (`RadarService::unhide()`, the same call as `PATCH {"unhide": true}`), answers the toast TXT-BOT-066 and draws the
 *   card again — without the `🙈` line and the button. A second press (an old card) answers the same: nothing is left
 *   to clear.
 * - DEV-033 (`bot.dev033` on, LB-BOT-024): the card's button reads `🙈 Скрытое (N)` and opens the rule list (`hr`,
 *   `HiddenRulesKeyboard`); `✖ <rule>` (`rr:<rule>`) removes that rule (`RadarHideRuleService::removeOne()`, toast
 *   `subs.rule_removed`) and shows the list again, or the card once none is left; `ra` asks first
 *   (`subs.unhide_all_confirm`, `ConfirmKeyboard`), `ray` clears them all, the cancel goes back to the list.
 *
 * Every write is idempotent by itself (a rule already gone is the same answer), so no row memo is kept. A switch that
 * turned off meanwhile answers the toast `radar.soon`; a radar deleted meanwhile is an outdated button.
 */
final readonly class RadarHiddenRules
{
    public function __construct(private RadarService $radars, private RadarHideRuleService $rules) {}

    /** @return list<Reply> */
    public function handle(BotContext $ctx, Radar $radar, string $op, ?string $rule = null): array
    {
        $dev033 = Config::get('bot.dev033') === true;

        try {
            return match (true) {
                $op === 'ra' && ! $dev033, $op === 'ray' => $this->unhideAll($ctx, $radar),
                $op === 'ra' => [new SilentAnswer, $this->confirmation($ctx, $radar)],
                $op === 'rr' => $this->removeOne($ctx, $radar, CallbackCodec::fromBase36((string) $rule) ?? 0),
                default => [new SilentAnswer, $this->list($ctx, $radar)],
            };
        } catch (RadarsDisabled) {
            return [new Toast(BotText::plain('radar.soon', [], $ctx->locale))];
        } catch (ModelNotFoundException) {
            return StaleCallbackHandler::replies($ctx->locale);
        }
    }

    /** @return list<Reply> */
    private function unhideAll(BotContext $ctx, Radar $radar): array
    {
        $current = $this->radars->unhide($ctx->user, $radar);

        return SubsCommand::answeredCard($ctx, $current, new Toast(BotText::plain('subs.hidden_shown', [], $ctx->locale)));
    }

    /** @return list<Reply> */
    private function removeOne(BotContext $ctx, Radar $radar, int $ruleId): array
    {
        $this->rules->removeOne($ctx->user, $radar, $ruleId);

        return [new Toast(BotText::plain('subs.rule_removed', [], $ctx->locale)), $this->list($ctx, $radar)];
    }

    /** The rule list (DEV-033), or the card once the radar has no rule left. */
    private function list(BotContext $ctx, Radar $radar): EditMessage
    {
        $rules = $radar->hideRules()->orderBy('id')->get();

        if ($rules->isEmpty()) {
            return SubsCommand::card($ctx, $radar);
        }

        $reference = SubsCommand::reference($ctx);
        $names = [];

        foreach ($rules as $rule) {
            /** @var RadarHideRule $rule */
            $names[(int) $rule->id] = RadarCardRenderer::ruleName($radar, $rule, $ctx->locale, $reference);
        }

        return new EditMessage(RadarScreenText::underTitle($radar, 'subs.hidden_rules', $ctx->locale), HiddenRulesKeyboard::for($radar, $names, $ctx->locale));
    }

    private function confirmation(BotContext $ctx, Radar $radar): EditMessage
    {
        $keyboard = ConfirmKeyboard::for(
            BotText::plain('subs.buttons.unhide_all', [], $ctx->locale),
            CallbackCodec::encode('sb', $radar->id, 'ray'),
            BotText::plain('subs.buttons.delete_cancel', [], $ctx->locale),
            CallbackCodec::encode('sb', $radar->id, 'hr'),
        );

        return new EditMessage(RadarScreenText::text('subs.unhide_all_confirm', $ctx->locale), $keyboard);
    }
}
