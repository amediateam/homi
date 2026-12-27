<?php

/*
|--------------------------------------------------------------------------
| Repeats of one flat among channel listings, and HOMI's medians (WP-104)
|--------------------------------------------------------------------------
|
| `enabled` (MATCHING_ENABLED): new merges; off, the listings already merged stay merged. `version` goes into the log of
| merges: raise it with every change of a rule. Percentages: how far apart two listings may be and still be one flat.
|
*/

return [
    'enabled' => filter_var(env('MATCHING_ENABLED', true), FILTER_VALIDATE_BOOL),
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
