<?php

namespace App\Telegram\Client\Exceptions;

/** `400` "message to edit not found" (WP-50): the message was deleted; a handler sends a new one instead. */
final class MessageNotFound extends BadRequest {}
