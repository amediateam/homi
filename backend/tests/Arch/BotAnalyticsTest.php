<?php

use App\Services\Analytics\ActionLogger;
use App\Telegram\Analytics\BotEvents;

arch('keeps action log writes in BotEvents')
    ->expect(['App\\Telegram', 'App\\Services\\Telegram', 'App\\Services\\Delivery', 'App\\Jobs\\Telegram', 'App\\Jobs\\Delivery', 'App\\Jobs\\Radar'])
    ->not->toUse(ActionLogger::class)
    ->ignoring(BotEvents::class);
