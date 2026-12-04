<?php

namespace App\Telegram\Client\Exceptions;

/** `400` "message is not modified" (WP-50): an edit to the same content; a handler treats it as done. */
final class MessageNotModified extends BadRequest {}
