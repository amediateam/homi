<?php

namespace App\Telegram\Client\Exceptions;

use App\Telegram\Client\TelegramException;

/** A `400` of the Bot API that no narrower class names (WP-50): a malformed request, a chat that does not exist. */
class BadRequest extends TelegramException {}
