<?php

namespace App\Services\Delivery;

use Illuminate\Support\Facades\Cache;

final class DeliveryPause
{
    public const string KEY = 'delivery:paused';

    public function isOn(): bool
    {
        return Cache::get(self::KEY, false) === true;
    }

    public function on(): void
    {
        Cache::forever(self::KEY, true);
    }

    public function off(): void
    {
        Cache::forget(self::KEY);
    }
}
