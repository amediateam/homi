<?php

namespace App\Enums\Telegram;

/**
 * What a stored update is to the bot's router (WP-51): a command of this bot, plain text, a voice message, a shared
 * contact, a button press, a change of the bot's membership in a chat, any other message, or an update the bot does not
 * handle (no sender, a bot as the sender, or a type outside the router's list).
 */
enum UpdateKind: string
{
    case Command = 'command';
    case Text = 'text';
    case Voice = 'voice';
    case Contact = 'contact';
    case Callback = 'callback';
    case ChatMember = 'chat_member';
    case OtherMessage = 'other_message';
    case Ignored = 'ignored';

    /** A message in a chat: the kinds the message handlers and the message fallback take. */
    public function isMessage(): bool
    {
        return in_array($this, [self::Command, self::Text, self::Voice, self::Contact, self::OtherMessage], true);
    }
}
