<?php

namespace App\Telegram\Client\Exceptions;

/** `400` "message can't be edited" (WP-50): too old or not the bot's; a handler sends a new one instead. */
final class MessageCantBeEdited extends BadRequest {}
