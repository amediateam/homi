<?php

/*
|--------------------------------------------------------------------------
| Map tiles
|--------------------------------------------------------------------------
|
| `tiles_url` (MAP_TILES_URL) is the address of HOMI's own basemap, `map.tiles_url` of `GET /reference`: an `https`
| address of a `.pmtiles` file, or a vector tile template with `{z}/{x}/{y}`. Blank (or anything else) is null, and
| the Mini App draws the public OpenStreetMap raster. It is read through `App\Support\MapTiles`, which checks it. The
| host must also be in the Mini App's CSP_TILE_HOSTS.
|
*/

return [

    'tiles_url' => env('MAP_TILES_URL'),

];
