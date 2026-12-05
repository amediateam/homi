<?php

namespace App\Telegram\Client\Exceptions;

use App\Telegram\Client\TelegramException;

/**
 * A `403` that says the chat cannot be written to any more (WP-50): the user blocked the bot, the account is
 * deactivated, or the bot was kicked from the group. WP-57 stops further sends to that chat for good.
 */
final class ChatUnreachable extends TelegramException {}
