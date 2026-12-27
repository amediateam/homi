<?php

return [
    'enabled' => env('MATCHING_ENABLED', true),
    'version' => 1,
    'candidate_limit' => 50,
    'area_percent' => 3,
    'rent_percent' => 15,
    'sale_percent' => 10,
    'shared_photos' => 2,

    'medians' => [
        'min_count' => 8,
        'days' => 60,
        'tashkent_channel_limit' => 3,
        'rent_long' => [50, 20_000],
        'sale' => [5_000, 5_000_000],
    ],
];
