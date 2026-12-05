<?php

namespace App\Telegram\Replies;

/**
 * What a handler returns (WP-51, "Replies"): a list of these, run in order by `Responder`. A text given as a string is
 * plain and escaped; an `HtmlString` (from `BotText::get()` or `Html`) is sent as it is.
 */
interface Reply {}
