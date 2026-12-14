<?php

namespace App\Enums\Support;

enum ThreadStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Blocked = 'blocked';
}
