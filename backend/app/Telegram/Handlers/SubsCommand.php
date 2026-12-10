<?php

namespace App\Telegram\Handlers;

use App\Models\Radar;
use App\Services\Identity\SettingsService;
use App\Services\Radar\RadarWriteLimit;
use App\Services\Sources\SourceContext;
use App\Services\Telegram\WizardReference;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Handlers\Subs\RadarDelete;
use App\Telegram\Handlers\Subs\RadarEdit;
use App\Telegram\Handlers\Subs\RadarHiddenRules;
use App\Telegram\Handlers\Subs\RadarRowMemo;
use App\Telegram\Handlers\Subs\RadarStateActions;
use App\Telegram\Keyboards\RadarCardKeyboard;
use App\Telegram\Keyboards\RadarListKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RadarCardRenderer;
use App\Telegram\Rendering\RadarScreenText;
use App\Telegram\Rendering\RadarTitle;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;

/**
 * `/subs` and the radar screens (WP-55; BOT-015, BOT-063 … BOT-068): the command sends the list as a new message,
 * `k1:sb:0:ls` edits the pressed message into it, `k1:sb:<radar>:op` into the radar card; every other operation of
 * `k1:sb:<radar>:<op>` goes to its handler — `ps`, `on`, `dg`, `in` (`RadarStateActions`), `ra` and, with `bot.dev033`
 * on, `hr`, `rr:<rule>`, `ray` (`RadarHiddenRules`), `dl`, `dly`, `dln` (`RadarDelete`), `ed` (`RadarEdit`).
 *
 * `accepts()` checks the shape only, so the router's radar switch (DEC-51: «скоро» while radars are off; the
 * registration carries the radar mark for every operation) comes before any query. The radar is always found through
 * the actor's relation: a radar that is gone or of another user is an outdated button (SEC-REQ-014) — except the
 * delete confirmation, whose second press answers like the first (`RadarDelete`). Every view is drawn from the server
 * state at press time; the list is in creation order and counts the active radars against `radar.max`.
 *
 * Every write counts against the per-user radar-write bucket it shares with the API (`RadarWriteLimit`, SEC-REQ-027):
 * over it the press answers the toast `common.slow_down` and writes nothing.
 */
final readonly class SubsCommand implements CallbackHandler, CommandHandler
{
    /** A radar key: an upper-case ULID (`Radar::newUniqueId()`). */
    private const string RADAR = '/^[0-9A-HJKMNP-TV-Z]{26}$/D';

    /** @var list<string> */
    private const array OPS = ['op', 'ps', 'on', 'dg', 'in', 'ra', 'ed', 'dl', 'dly', 'dln'];

    /** @var list<string> the operations of DEV-033's rule list (`bot.dev033`) */
    private const array DEV033 = ['hr', 'ray'];

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $args = $payload->args;

        if ($payload->action !== 'sb') {
            return false;
        }

        if ($args === ['0', 'ls']) {
            return true;
        }

        if (count($args) < 2 || count($args) > 3 || preg_match(self::RADAR, $args[0]) !== 1) {
            return false;
        }

        $dev033 = Config::get('bot.dev033') === true;

        return count($args) === 2
            ? in_array($args[1], self::OPS, true) || ($dev033 && in_array($args[1], self::DEV033, true))
            : $dev033 && $args[1] === 'rr' && (CallbackCodec::fromBase36($args[2]) ?? 0) > 0;
    }

    /** @param  string|CallbackPayload  $payload  the command's text, or the pressed `k1:sb:…` */
    public function handle(BotContext $ctx, string|CallbackPayload $payload): array
    {
        if (! $payload instanceof CallbackPayload) {
            return [self::list($ctx, edit: false)];
        }

        [$key, $op] = $payload->args;

        if ($key === '0') {
            return [new SilentAnswer, self::list($ctx, edit: true)];
        }

        if ($this->writes($op) && RadarRowMemo::get($ctx) === null && ! RadarWriteLimit::attempt($ctx->user)) {
            return [new Toast(BotText::plain('common.slow_down', [], $ctx->locale))];
        }

        $radar = $ctx->user->radars()->find($key);

        if ($op === 'dly') {
            return app(RadarDelete::class)->confirmed($ctx, $radar);
        }

        if (! $radar instanceof Radar) {
            return StaleCallbackHandler::replies($ctx->locale);
        }

        return match ($op) {
            'op' => [new SilentAnswer, self::card($ctx, $radar)],
            'ps', 'on', 'dg', 'in' => app(RadarStateActions::class)->handle($ctx, $radar, $op),
            'ra', 'hr', 'rr', 'ray' => app(RadarHiddenRules::class)->handle($ctx, $radar, $op, $payload->args[2] ?? null),
            'dl', 'dln' => app(RadarDelete::class)->handle($ctx, $radar, $op),
            default => app(RadarEdit::class)->begin($ctx, $radar),
        };
    }

    /**
     * Whether the operation writes (SEC-REQ-027, `RadarWriteLimit`): pause, resume, mode, clearing the hidden rules (with
     * `bot.dev033` on `ra` only asks; `ray` clears), removing a rule, the delete confirmation. A retry of a decided row
     * (its `RadarRowMemo`) is not counted again.
     */
    private function writes(string $op): bool
    {
        return in_array($op, ['ps', 'on', 'dg', 'in', 'ray', 'rr', 'dly'], true) || ($op === 'ra' && Config::get('bot.dev033') !== true);
    }

    /**
     * The radar list (TXT-BOT-058) or the empty state (TXT-BOT-057): a new message, or the edit of the pressed one (or
     * of `$messageId`).
     */
    public static function list(BotContext $ctx, bool $edit, ?int $messageId = null): SendMessage|EditMessage
    {
        $locale = $ctx->locale;
        $radars = array_values($ctx->user->radars()->orderBy('created_at')->orderBy('id')->get()->all());

        $text = RadarScreenText::list(count($radars), count(array_filter($radars, static fn (Radar $radar): bool => $radar->active)), $locale);

        $keyboard = RadarListKeyboard::for($radars, $radars === [] ? [] : RadarTitle::many($radars, $locale), $locale);

        return $edit ? new EditMessage($text, $keyboard, $messageId) : new SendMessage($text, $keyboard);
    }

    /** The radar card (TXT-BOT-060) in the pressed message (or in `$messageId`), drawn from the radar as stored now. */
    public static function card(BotContext $ctx, Radar $radar, ?int $messageId = null): EditMessage
    {
        $rules = $radar->hideRules()->orderBy('id')->get();
        $text = RadarCardRenderer::text($radar, $rules, $ctx->locale, self::reference($ctx));

        return new EditMessage($text, RadarCardKeyboard::for($radar, $rules->count(), $ctx->locale), $messageId);
    }

    /** The reference adapter of the actor (the summary rows' names). */
    public static function reference(BotContext $ctx): WizardReference
    {
        return WizardReference::for(new SourceContext($ctx->locale, app(SettingsService::class)->get($ctx->user)->currency->value, $ctx->user));
    }

    /**
     * The replies of a press that leaves the card in place: an answer, then the card drawn again.
     *
     * @return list<Reply>
     */
    public static function answeredCard(BotContext $ctx, Radar $radar, Reply $answer): array
    {
        return [$answer, self::card($ctx, $radar)];
    }
}
