<?php

namespace App\Enums;

/** What became of one item of a push (WP-102, `docs/api/intake.md`). */
enum IntakeItemStatus: string
{
    /** Stored; HOMI processes it next. */
    case Accepted = 'accepted';
    /** HOMI already holds this `source_version` of the listing; nothing was stored. */
    case Duplicate = 'duplicate';
    /** Older than the version HOMI holds; kept for audit, never applied. */
    case Stale = 'stale';
    /** Not valid: `errors` names the fields. Nothing was stored. */
    case Rejected = 'rejected';
}
