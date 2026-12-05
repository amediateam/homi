<?php

use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\SourceServiceProvider;
use App\Providers\TelegramServiceProvider;
use App\Providers\TelescopeServiceProvider;

return [
    AppServiceProvider::class,
    HorizonServiceProvider::class,
    SourceServiceProvider::class,
    TelegramServiceProvider::class,
    TelescopeServiceProvider::class,
];
