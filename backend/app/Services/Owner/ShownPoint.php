<?php

namespace App\Services\Owner;

use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * The point seekers see instead of an owner's true point (WP-84, "Location"; SEC-REQ-052, SEC-040).
 *
 * The true point is snapped to a cell of a `grid_m` grid in Web-Mercator coordinates (EPSG:3857); `h` is the HMAC-SHA-256
 * of `shown|<owner user id>|<cell x>|<cell y>` keyed with `SHOWN_POINT_SECRET` — never of the exact point and never of
 * the listing. Its first two bytes give the bearing (0 … 360°), the next two `u` (0 … 1), and the distance is
 * `sqrt(u × (max² − min²) + min²)`, uniform over the ring of `min_offset_m` … `max_offset_m`. The offset is measured in
 * ground metres on the sphere (the grid's 100 Mercator metres are about 75 ground metres at Tashkent), so the shown
 * point is at most half a cell's diagonal plus 420 m — under 491 m — from the true point, and the circle of
 * `geo_radius_m` (500) always contains the true point. One owner gets one shown point per cell, a move inside the
 * cell changes nothing, and another account gets another one.
 */
final class ShownPoint
{
    /** WGS 84's semi-major axis: the radius of Web-Mercator. */
    private const float MERCATOR_RADIUS = 6378137.0;

    /** The mean Earth radius the ground offset is measured on (IUGG). */
    public const float EARTH_RADIUS = 6371008.8;

    /** The key of `local` and `testing` while the secret is blank: no secret, stated in the code. */
    private const string LOCAL_KEY = 'homi-local-shown-point-stand-in';

    private static bool $warned = false;

    /** Whether `SHOWN_POINT_SECRET` is set (publish refuses without it outside `local` and `testing`). */
    public static function configured(): bool
    {
        return trim(Config::string('owner.shown_point.secret')) !== '';
    }

    /** Whether a shown point can be derived here: a secret, or the stand-in of `local` and `testing`. */
    public static function available(): bool
    {
        return self::configured() || App::environment(['local', 'testing']);
    }

    /** The shown point of `$true` for the owner `$ownerId`; `SourceUnavailable` without a secret outside local and testing. */
    public static function for(int $ownerId, GeoPoint $true): GeoPoint
    {
        $grid = (float) Config::integer('owner.shown_point.grid_m');
        [$x, $y] = self::mercator($true);
        $cellX = (int) floor($x / $grid);
        $cellY = (int) floor($y / $grid);

        $h = hash_hmac('sha256', "shown|{$ownerId}|{$cellX}|{$cellY}", self::key(), true);
        $bearing = self::uint16($h, 0) / 65536 * 360.0;
        $u = self::uint16($h, 2) / 65535;
        $min = (float) Config::integer('owner.shown_point.min_offset_m');
        $max = (float) Config::integer('owner.shown_point.max_offset_m');
        $distance = sqrt($u * ($max ** 2 - $min ** 2) + $min ** 2);

        return self::destination(self::geographic(($cellX + 0.5) * $grid, ($cellY + 0.5) * $grid), $bearing, $distance);
    }

    /** The centre of the cell of `$point` (tests measure the offset from it). */
    public static function cellCentre(GeoPoint $point): GeoPoint
    {
        $grid = (float) Config::integer('owner.shown_point.grid_m');
        [$x, $y] = self::mercator($point);

        return self::geographic((floor($x / $grid) + 0.5) * $grid, (floor($y / $grid) + 0.5) * $grid);
    }

    /** The great-circle distance in metres on the sphere of `EARTH_RADIUS`. */
    public static function metres(GeoPoint $a, GeoPoint $b): float
    {
        $lat1 = deg2rad($a->lat);
        $lat2 = deg2rad($b->lat);
        $sin = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(deg2rad($b->lon - $a->lon) / 2) ** 2;

        return 2 * self::EARTH_RADIUS * asin(min(1.0, sqrt($sin)));
    }

    /** Lets the next use of the stand-in warn again (tests). */
    public static function forgetStandInWarning(): void
    {
        self::$warned = false;
    }

    private static function key(): string
    {
        if (self::configured()) {
            return Config::string('owner.shown_point.secret');
        }

        if (! App::environment(['local', 'testing'])) {
            throw new SourceUnavailable('The shown point cannot be derived: SHOWN_POINT_SECRET is not set.');
        }

        if (! self::$warned) {
            self::$warned = true;
            Log::warning('SHOWN_POINT_SECRET is blank: the fixed stand-in key of local and testing derives the shown points.');
        }

        return self::LOCAL_KEY;
    }

    /** @return array{0: float, 1: float} EPSG:3857 x and y in Mercator metres */
    private static function mercator(GeoPoint $point): array
    {
        return [
            self::MERCATOR_RADIUS * deg2rad($point->lon),
            self::MERCATOR_RADIUS * log(tan(M_PI / 4 + deg2rad($point->lat) / 2)),
        ];
    }

    private static function geographic(float $x, float $y): GeoPoint
    {
        return new GeoPoint(rad2deg(2 * atan(exp($y / self::MERCATOR_RADIUS)) - M_PI / 2), rad2deg($x / self::MERCATOR_RADIUS));
    }

    /** The point `$metres` from `$from` along `$bearing` degrees on the sphere. */
    private static function destination(GeoPoint $from, float $bearing, float $metres): GeoPoint
    {
        $delta = $metres / self::EARTH_RADIUS;
        $theta = deg2rad($bearing);
        $lat1 = deg2rad($from->lat);
        $lon1 = deg2rad($from->lon);
        $lat2 = asin(sin($lat1) * cos($delta) + cos($lat1) * sin($delta) * cos($theta));
        $lon2 = $lon1 + atan2(sin($theta) * sin($delta) * cos($lat1), cos($delta) - sin($lat1) * sin($lat2));

        return new GeoPoint(rad2deg($lat2), rad2deg($lon2));
    }

    private static function uint16(string $bytes, int $offset): int
    {
        return (ord($bytes[$offset]) << 8) | ord($bytes[$offset + 1]);
    }
}
