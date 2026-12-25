<?php

/*
|--------------------------------------------------------------------------
| HOMI's own reference data (WP-96, DEC-154, DEC-155)
|--------------------------------------------------------------------------
| `path`: the committed data `reference:load` writes into the database. `cache_seconds`: how long the `native` driver
| keeps a built answer per language; a load and a new rate drop it at once.
|
| `rate`: the Central Bank's daily rates, read by `reference:refresh-rate` only, never by a request. A rate more than
| `max_change` (a share) away from the stored one is refused until an operator confirms it with `--force`; a day more
| than `max_days_ahead` after today in Tashkent is refused always, here and in the data file.
*/

return [
    'path' => resource_path('reference/reference.json'),

    'cache_seconds' => 3600,

    'rate' => [
        'url' => 'https://cbu.uz/uz/arkhiv-kursov-valyut/json/',
        'timeout' => 10,
        'max_change' => 0.2,
        'max_days_ahead' => 7,
    ],
];
