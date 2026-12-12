<?php

namespace App\Telegram\Handlers;

use App\Enums\Currency;
use App\Services\Identity\SettingsOptions;
use App\Services\Identity\SettingsService;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\SettingsPanelRenderer;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;

/**
 * The `/settings` buttons (WP-56, BOT-074, BTN-067 … BTN-072).
 *
 * - `k1:st:<row>:<value>`: `q` and `d` carry the index of an option of the current list (`SettingsOptions`, the
 *   source of the contract's `options`), `c` a currency code, `n` `1` or `0` (service news). A value outside the
 *   current list — an index the list no longer has, `01`, a code the contract does not know — fails `accepts()`, so
 *   the press is an outdated button (SEC-REQ-011).
 * - Any accepted press, also of the current option, saves through `SettingsService::patch()` (the target state, so a
 *   retried update stores the same value), answers with the toast `Сохранил ✅` (TXT-BOT-075) and re-renders the
 *   pressed message (BR-BOT-076); Telegram's "message is not modified" is success. Only the pressed panel changes.
 * - `k1:nop`: a section header (BTN-067), answered silently and nothing else (legacy, LB-BOT-026).
 *
 * The writes count against the per-user limits of the update router (SEC-REQ-027): every press is an interactive
 * update there; no other limiter applies. The language row is WP-52's `lg` with origin `s` (`SettingsLanguageView`).
 */
final readonly class SettingsCallback implements CallbackHandler
{
    public function __construct(
        private SettingsService $settings,
        private SettingsOptions $options,
        private SettingsPanelRenderer $panel,
    ) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $args = $payload->args;

        if ($payload->action === 'nop') {
            return $args === [];
        }

        if ($payload->action !== 'st' || count($args) !== 2) {
            return false;
        }

        return match ($args[0]) {
            'q' => self::index($args[1], count($this->options->quietHours())) !== null,
            'd' => self::index($args[1], count($this->options->digestHours())) !== null,
            'c' => Currency::tryFrom($args[1]) !== null,
            'n' => in_array($args[1], ['1', '0'], true),
            default => false,
        };
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        if ($payload->action === 'nop') {
            return [new SilentAnswer];
        }

        [$row, $value] = $payload->args;
        $change = match ($row) {
            'q' => ['quiet_hours' => $this->options->quietHours()[(int) self::index($value, count($this->options->quietHours()))]],
            'd' => ['digest_hours' => $this->options->digestHours()[(int) self::index($value, count($this->options->digestHours()))]],
            'c' => ['currency' => $value],
            default => ['service_news' => $value === '1'],
        };

        $panel = $this->panel->render($this->settings->patch($ctx->user, $change), $ctx->locale);

        return [new Toast(BotText::plain('toasts.saved', [], $ctx->locale)), new EditMessage($panel->text, $panel->keyboard)];
    }

    /** The index a button carries, canonical decimal (`0`, `1`, … without a leading zero) and inside the list; else null. */
    private static function index(string $value, int $count): ?int
    {
        if (preg_match('/^(?:0|[1-9]\d{0,2})$/D', $value) !== 1) {
            return null;
        }

        $index = (int) $value;

        return $index < $count ? $index : null;
    }
}
