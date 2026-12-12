<?php

namespace App\Exceptions\Parsing;

use RuntimeException;

/**
 * The language model's answer failed the schema of its task (WP-55, SEC-REQ-043): a type, an enum value, a range, a
 * length or a list size it does not allow, or no object at all. Nothing of the answer is used. The message never holds
 * the answer.
 */
final class LlmInvalidOutput extends RuntimeException
{
    public const string REASON = 'invalid_output';

    public readonly string $reason;

    public function __construct()
    {
        $this->reason = self::REASON;

        parent::__construct('The language model gave an answer outside its schema.');
    }
}
