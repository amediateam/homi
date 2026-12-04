<?php

namespace App\Telegram\Client\Exceptions;

/** `400` "query is too old" (WP-50): a callback query answered after Telegram's window; nothing to retry. */
final class QueryTooOld extends BadRequest {}
