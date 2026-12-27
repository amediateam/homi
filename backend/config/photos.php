<?php

/*
|--------------------------------------------------------------------------
| Copies of the channel listings' photos (WP-104)
|--------------------------------------------------------------------------
|
| HOMI fetches a photo once, checks it and shows only its own copy. `hosts`: the exact names of the collectors' media
| hosts, comma separated; empty = nothing is fetched and the photos wait.
|
*/

return [
    'hosts' => array_values(array_filter(array_map(
        static fn (string $host): string => strtolower(trim($host)),
        explode(',', (string) env('INTAKE_MEDIA_HOSTS', '')),
    ))),
    // Cap download bytes to leave memory for GD, which allocates outside PHP's memory_limit.
    'max_bytes' => 10 * 1024 * 1024,
    // A large decoded canvas can exhaust the worker's memory.
    'max_pixels' => 12_000_000,
];
