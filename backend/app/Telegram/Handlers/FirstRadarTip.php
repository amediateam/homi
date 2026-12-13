<?php

namespace App\Telegram\Handlers;

use App\Enums\RadarMode;
use App\Exceptions\Radar\RadarsDisabled;
use App\Jobs\Telegram\SendStarterList;
use App\Services\Identity\SettingsService;
use App\Services\Radar\RadarService;
use App\Services\Radar\RadarWriteLimit;
use App\Support\Telegram\BotRadarWrite;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\FirstRadarTipMessage;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;

/**
 * The answer of the first-radar tip (WP-54, BOT-053, BTN-032, BTN-033): `k1:tp:<radar>:in` (`⚡ Сразу`) sets the radar's
 * mode `instant`, `k1:tp:<radar>:dg` (`📬 Подборкой`) `digest` (`RadarService::setMode()`, the actor's own radar
 * only); the tip is edited in place — its keyboard removed, its last paragraph replaced by TXT-BOT-037 or
 * `tip.digest_chosen` with the user's digest hours — and the press is answered silently. A radar that is gone or of
 * another user is outdated. A retry of the row writes the same mode again and answers the same. Registered with the
 * radar mark of WP-51: while radars are off the router answers «скоро» before this runs. The choice is a radar write
 * (`RadarWriteLimit`, SEC-REQ-027, WP-55): over the bucket the toast `common.slow_down`, the mode and the tip unchanged.
 */
final readonly class FirstRadarTip implements CallbackHandler
{
    private const string RADAR = '/^[0-9A-HJKMNP-TV-Z]{26}$/D';

    public function __construct(private RadarService $radars, private SettingsService $settings) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        return $payload->action === 'tp' && count($payload->args) === 2
            && preg_match(self::RADAR, $payload->args[0]) === 1 && in_array($payload->args[1], ['in', 'dg'], true);
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        [$key, $answer] = $payload->args;
        $radar = $ctx->user->radars()->find($key);

        if ($radar === null) {
            return StaleCallbackHandler::replies($ctx->locale);
        }

        if (! RadarWriteLimit::attempt($ctx->user)) {
            return [new Toast(BotText::plain('common.slow_down', [], $ctx->locale))];
        }

        try {
            $saved = BotRadarWrite::run(fn () => $this->radars->setMode($ctx->user, $radar, $answer === 'dg' ? RadarMode::Digest : RadarMode::Instant));
        } catch (RadarsDisabled) {
            return [new Toast(BotText::plain('radar.soon', [], $ctx->locale))];
        }

        if ($saved->wasChanged('mode')) {
            app(BotEvents::class)->radar($ctx->user, 'bot_radar_updated', $saved, 'tip');
        }

        $times = FirstRadarTipMessage::times(SendStarterList::digestHours($ctx->user, $this->settings));

        return [new SilentAnswer, new EditMessage(FirstRadarTipMessage::text($ctx->locale, $times, $answer === 'dg' ? 'dg' : 'in'))];
    }
}
