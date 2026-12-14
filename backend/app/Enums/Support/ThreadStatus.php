<?php

namespace App\Enums\Support;

/** Lifecycle state of a support thread (`open`, `closed`, or `blocked`). */
enum ThreadStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Blocked = 'blocked';
}
