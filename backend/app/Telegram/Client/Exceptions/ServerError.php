<?php

namespace App\Telegram\Client\Exceptions;

use App\Telegram\Client\TelegramException;

/** A `5xx` of the Bot API, or an answer of a 5xx that is not the Bot API's, after the client's retries (WP-50). */
final class ServerError extends TelegramException {}
