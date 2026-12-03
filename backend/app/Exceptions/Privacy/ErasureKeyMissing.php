<?php

namespace App\Exceptions\Privacy;

use RuntimeException;

/**
 * `ERASURE_SUBJECT_KEY` is blank or shorter than 32 bytes outside `local` and `testing` (WP-47): an erasure or a replay
 * would write or look for hashes no later key can match, so it refuses before it changes anything. The message names
 * the env key, never a value.
 */
final class ErasureKeyMissing extends RuntimeException
{
    public static function make(): self
    {
        return new self('ERASURE_SUBJECT_KEY is blank or shorter than 32 bytes: set it (random, at least 32 bytes, per environment) before erasing or replaying erasures.');
    }
}
