<?php

namespace App\Telegram\Handlers;

use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Alert;
use App\Telegram\Replies\EditKeyboard;
use App\Telegram\Replies\Reply;

/**
 * The answer to a button the bot no longer stands behind (WP-51, "Outdated buttons"; BOT-023, TXT-BOT-039,
 * BR-BOT-009): the alert `bot.stale.alert` and the removal of the pressed message's keyboard. It writes nothing; a
 * failed removal (the message is gone) and a late answer are ignored by the responder.
 *
 * The router uses it for data the codec cannot decode (another version, forged, truncated, too long), an action
 * without a handler and `accepts()` false — the wizard's `sid` check included. A handler returns `replies()` itself
 * for an object that does not exist for the actor ("not found" and "not yours" look the same, SEC-REQ-014); WP-53
 * passes `removeKeyboard: false` for a card whose listing is gone, so the card keeps its buttons.
 */
final class StaleCallbackHandler
{
    /** @return list<Reply> */
    public static function replies(string $locale, bool $removeKeyboard = true): array
    {
        $alert = new Alert(BotText::plain('stale.alert', [], $locale));

        return $removeKeyboard ? [$alert, new EditKeyboard(null)] : [$alert];
    }
}
