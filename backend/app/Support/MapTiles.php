<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * HOMI's own tile address (`maps.tiles_url`, MAP_TILES_URL), only in a form the Mini App can read
 * (`frontend/app/features/map/tiles.ts`): an `https` address of a `.pmtiles` file, with or without a query or fragment,
 * or a template with `{z}/{x}/{y}`. A value with credentials in it is refused too, since the answer is public.
 */
final class MapTiles
{
    /** An `https` address with a host and a path, without credentials or spaces. */
    private const string HTTPS = '~^https://[^/?#@\s]+/\S*$~i';

    /** As the client's `PMTILES_FILE`. */
    private const string PMTILES_FILE = '~\.pmtiles(?:[?#]\S*)?$~i';

    private const string TEMPLATE = '{z}/{x}/{y}';

    /** The configured address, or null when it is blank or invalid; an invalid one is logged once an hour. */
    public static function url(): ?string
    {
        $value = Config::get('maps.tiles_url');
        $url = is_string($value) ? trim($value) : '';

        if ($url === '') {
            return null;
        }

        if (preg_match(self::HTTPS, $url) === 1 && (preg_match(self::PMTILES_FILE, $url) === 1 || str_contains($url, self::TEMPLATE))) {
            return $url;
        }

        // The value is not logged: it may carry a key in its query.
        if (Cache::add('maps:tiles:invalid-logged', true, 3600)) {
            Log::warning('maps.tiles.invalid: MAP_TILES_URL is not an https .pmtiles address or a {z}/{x}/{y} template; it counts as blank.');
        }

        return null;
    }
}
