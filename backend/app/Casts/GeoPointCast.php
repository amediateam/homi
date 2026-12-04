<?php

namespace App\Casts;

use App\Services\Sources\Data\GeoPoint;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A `geography(Point,4326)` column as a `GeoPoint` (WP-84). Written as EWKT, which PostGIS reads into the column and
 * SQLite keeps as text; read back from PostgreSQL's hexadecimal EWKB or from that text. No PostGIS function is needed
 * to read or write a point, so the default SQLite test suite runs the same model code.
 *
 * @implements CastsAttributes<GeoPoint|null, GeoPoint|null>
 */
final class GeoPointCast implements CastsAttributes
{
    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?GeoPoint
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The point of [{$key}] is not text.");
        }

        return self::parse($value);
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! $value instanceof GeoPoint) {
            throw new InvalidArgumentException("The point of [{$key}] must be a GeoPoint.");
        }

        return self::ewkt($value);
    }

    /** The point as EWKT, the text PostGIS reads into a geography column (`SRID=4326;POINT(lon lat)`). */
    public static function ewkt(GeoPoint $point): string
    {
        return sprintf('SRID=4326;POINT(%s %s)', self::number($point->lon), self::number($point->lat));
    }

    /** A coordinate without exponent and without trailing zeros. */
    private static function number(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }

    /** A point from EWKT or WKT text, or from (extended) WKB in hexadecimal, as PostgreSQL answers a geography. */
    public static function parse(string $value): GeoPoint
    {
        if (preg_match('/^(?:SRID=\d+;)?POINT\s*\(\s*(-?[\d.]+(?:[eE][-+]?\d+)?)\s+(-?[\d.]+(?:[eE][-+]?\d+)?)\s*\)$/i', trim($value), $match) === 1) {
            return new GeoPoint((float) $match[2], (float) $match[1]);
        }

        if (preg_match('/^[0-9a-fA-F]+$/', $value) !== 1 || strlen($value) % 2 !== 0) {
            throw new InvalidArgumentException('Not a point.');
        }

        $bytes = (string) hex2bin($value);
        $little = ord($bytes[0] ?? "\0") === 1;
        $type = unpack($little ? 'V' : 'N', substr($bytes, 1, 4));
        $type = is_array($type) && is_int($type[1] ?? null) ? $type[1] : 0;

        if (($type & 0xFF) !== 1) {
            throw new InvalidArgumentException('Not a point.');
        }

        $offset = 5 + (($type & 0x20000000) !== 0 ? 4 : 0);
        $coordinates = unpack($little ? 'ex/ey' : 'Ex/Ey', substr($bytes, $offset, 16));

        if (! is_array($coordinates) || ! is_float($coordinates['x'] ?? null) || ! is_float($coordinates['y'] ?? null)) {
            throw new InvalidArgumentException('Not a point.');
        }

        return new GeoPoint($coordinates['y'], $coordinates['x']);
    }
}
