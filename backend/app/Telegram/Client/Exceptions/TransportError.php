<?php

namespace App\Telegram\Client\Exceptions;

use App\Telegram\Client\TelegramException;

/**
 * A call that was sent and not answered, after the client's retries (WP-50): a timeout, a connection error, or any
 * other failure of the HTTP client. Named by the failure's class and the address with the token replaced by
 * `bot***`; the HTTP client's own exception, whose message quotes the address, is never chained.
 */
final class TransportError extends TelegramException {}
