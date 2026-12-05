<?php

namespace App\Telegram\Client\Exceptions;

use App\Telegram\Client\TelegramException;

/** `401`, or `404` for an unknown token (WP-50): the configured token is not a valid bot token. */
final class Unauthorized extends TelegramException {}
