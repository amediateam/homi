<?php

namespace App\Exceptions\Identity;

use App\Exceptions\Sources\SourceUnavailable;

/**
 * No new Telegram user can be created now (WP-47): outside `local` and `testing` `ERASURE_SUBJECT_KEY` is unusable, so
 * the erasure ledger cannot tell whether the subject was blocked at an erasure (DEC-116). `POST /auth/telegram` answers
 * WP-10's `503 source_unavailable`; an existing user signs in as before. The message names nothing of the user.
 */
final class NewUserRefused extends SourceUnavailable
{
    public function __construct()
    {
        parent::__construct('Sign-in is unavailable for new users right now.');
    }
}
