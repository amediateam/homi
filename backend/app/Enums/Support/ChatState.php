<?php

namespace App\Enums\Support;

/** Reachability of a support user or operator private chat (`unknown`, `active`, or `blocked`). */
enum ChatState: string
{
    case Unknown = 'unknown';
    case Active = 'active';
    case Blocked = 'blocked';
}
