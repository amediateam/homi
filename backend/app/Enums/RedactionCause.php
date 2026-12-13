<?php

namespace App\Enums;

/**
 * Why a seeker's text leaves the owner's chat (WP-89, P17): `Erased` when a user's erasure removed the request,
 * `Pruned` when retention removed the texts or the request. `EraseBotNotice` renders `requests.owner.erased` or
 * `requests.owner.texts_pruned` from it.
 */
enum RedactionCause: string
{
    case Erased = 'erased';
    case Pruned = 'pruned';

    /** The bot text that replaces the owner's message. */
    public function textKey(): string
    {
        return match ($this) {
            self::Erased => 'requests.owner.erased',
            self::Pruned => 'requests.owner.texts_pruned',
        };
    }
}
