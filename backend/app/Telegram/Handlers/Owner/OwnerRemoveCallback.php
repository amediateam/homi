<?php

namespace App\Telegram\Handlers\Owner;

use App\Services\Owner\OwnerVerificationService;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\OwnerText;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;

/**
 * `🗑 Убрать номер` under the status of a verified owner (WP-56, BOT-079, BTN-075): `k1:ow:rm`. The action carries no
 * id and acts on the presser only: the presser's verification is deleted at once and the pressed message becomes
 * TXT-BOT-080 without buttons, answered silently (BR-BOT-084, legacy; LB-BOT-023). A press on an old copy, or from a
 * user without a verification, answers the same and deletes nothing else.
 *
 * With `bot.dev032` on (DEV-032): `rm` first shows `owner.remove_confirm` with `🗑 Да, убрать` (`k1:ow:rmy`, style
 * `danger`) · `✖️ Отмена` (`k1:ow:rmn`); `rmy` removes as above, `rmn` restores the status with its button. While the
 * flag is off `rmy` and `rmn` are outdated buttons.
 */
final readonly class OwnerRemoveCallback implements CallbackHandler
{
    public function __construct(private OwnerVerificationService $owners) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $allowed = self::confirms() ? ['rm', 'rmy', 'rmn'] : ['rm'];

        return $payload->action === 'ow' && count($payload->args) === 1 && in_array($payload->args[0], $allowed, true);
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        $step = $payload->args[0];

        if ($step === 'rm' && self::confirms()) {
            $keyboard = InlineKeyboard::make()
                ->callback(BotText::plain('owner.remove_yes', [], $ctx->locale), CallbackCodec::encode('ow', 'rmy'))->danger()
                ->callback(BotText::plain('owner.remove_cancel', [], $ctx->locale), CallbackCodec::encode('ow', 'rmn'));

            return [new SilentAnswer, new EditMessage(OwnerText::text('owner.remove_confirm', $ctx->locale), $keyboard)];
        }

        if ($step === 'rmn' && $this->owners->statusOf($ctx->user) !== null) {
            return [new SilentAnswer, new EditMessage(OwnerText::status($ctx->locale), OwnerCommand::statusKeyboard($ctx->locale))];
        }

        if ($step !== 'rmn') {
            $this->owners->remove($ctx->user);
            app(BotEvents::class)->add($ctx->user, 'bot_owner_removed');
        }

        return [new SilentAnswer, new EditMessage(OwnerText::text('owner.removed', $ctx->locale))];
    }

    /** DEV-032: the removal asks first. */
    private static function confirms(): bool
    {
        return Config::get('bot.dev032') === true;
    }
}
