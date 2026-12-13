<?php

namespace App\Enums\Delivery;

enum BroadcastStatus: string
{
    case Draft = 'draft';
    case Counted = 'counted';
    case Running = 'running';
    case Paused = 'paused';
    case Done = 'done';
}
