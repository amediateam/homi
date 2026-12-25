<?php

namespace App\Exceptions\Owner;

use App\Exceptions\ApiException;
use Throwable;

/**
 * The status was not changed yet: the bot asked its owner a question in the chat, and the answer there decides
 * (WP-95, BR-API-202). Only a stub scenario answers it: HOMI's bot asks nothing about a change of status.
 */
final class OwnerAnswerInBot extends ApiException
{
    public function __construct(string $message = 'The question about this change is in the chat with the bot.', ?Throwable $previous = null)
    {
        parent::__construct($message, 409, 'owner_answer_in_bot', previous: $previous);
    }
}
