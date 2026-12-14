<?php

namespace App\Enums\Support;

enum ChatState: string
{
    case Unknown = 'unknown';
    case Active = 'active';
    case Blocked = 'blocked';
}
