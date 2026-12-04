<?php

namespace App\Console\Commands\Owner;

use App\Models\GeoBoundary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Loads HOMI's own boundaries (WP-84, DEC-79) from a GeoJSON FeatureCollection: every feature carries `kind`
 * (`country`, `city`, `district`), `code` and, for a district, `city_code`, and a Polygon or MultiPolygon in WGS 84.
 * Every city and district code must be one of `GET /reference` (the district of its city): otherwise the command
 * lists the codes it could not map and loads nothing. A load replaces every row in one transaction, with the
 * dataset's source, licence and attribution (Q-DATA-051: the dataset is not chosen yet, `UNVERIFIED`). PostgreSQL
 * with PostGIS only; run once per environment, again for a new dataset.
 */
#[Signature('geo:load-boundaries {path : A GeoJSON FeatureCollection} {--source= : Where the dataset comes from} {--licence= : The dataset\'s licence} {--attribution= : The attribution the picker shows}')]
#[Description('Load the country, city and district boundaries of the owner cabinet into geo_boundaries (PostGIS).')]
final class GeoLoadBoundaries extends Command
{
    public function handle(SourceManager $sources): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->error('The boundaries need PostgreSQL with PostGIS.');

            return self::FAILURE;
        }

        $meta = [];

        foreach (['source', 'licence', 'attribution'] as $option) {
            $value = $this->option($option);

            if (! is_string($value) || trim($value) === '') {
                $this->error("--{$option} is required.");

                return self::FAILURE;
            }

            $meta[$option] = trim($value);
        }

        $features = $this->features((string) $this->argument('path'));

        if ($features === null) {
            return self::FAILURE;
        }

        $unknown = $this->unknownCodes($features, $sources);

        if ($unknown !== []) {
            $this->error('Codes not in the reference, nothing loaded: '.implode(', ', $unknown));

            return self::FAILURE;
        }

        DB::transaction(function () use ($features, $meta): void {
            DB::table('geo_boundaries')->delete();
            $now = now();

            foreach ($features as $feature) {
                DB::insert(
                    'insert into geo_boundaries (kind, code, city_code, geom, source, licence, attribution, loaded_at)'
                    .' values (?, ?, ?, ST_Multi(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)), ?, ?, ?, ?)',
                    [$feature['kind'], $feature['code'], $feature['city_code'], $feature['geometry'], $meta['source'], $meta['licence'], $meta['attribution'], $now],
                );
            }
        });

        $this->info(count($features).' boundaries loaded.');

        return self::SUCCESS;
    }

    /** @return list<array{kind: string, code: string, city_code: string|null, geometry: string}>|null */
    private function features(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read {$path}.");

            return null;
        }

        try {
            $collection = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->error("{$path} is not JSON.");

            return null;
        }

        if (! is_array($collection) || ($collection['type'] ?? null) !== 'FeatureCollection' || ! is_array($collection['features'] ?? null)) {
            $this->error("{$path} is not a GeoJSON FeatureCollection.");

            return null;
        }

        $features = [];

        foreach ($collection['features'] as $index => $feature) {
            $properties = is_array($feature) && is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
            $geometry = is_array($feature) && is_array($feature['geometry'] ?? null) ? $feature['geometry'] : [];
            $kind = $properties['kind'] ?? null;
            $code = $properties['code'] ?? null;
            $cityCode = $properties['city_code'] ?? null;

            if (! in_array($kind, [GeoBoundary::COUNTRY, GeoBoundary::CITY, GeoBoundary::DISTRICT], true) || ! is_string($code) || $code === ''
                || ($kind === GeoBoundary::DISTRICT && (! is_string($cityCode) || $cityCode === ''))
                || ! in_array($geometry['type'] ?? null, ['Polygon', 'MultiPolygon'], true)) {
                $this->error("Feature {$index} needs kind, code (and city_code for a district) and a Polygon or MultiPolygon.");

                return null;
            }

            $features[] = [
                'kind' => $kind,
                'code' => $code,
                'city_code' => $kind === GeoBoundary::DISTRICT && is_string($cityCode) ? $cityCode : null,
                'geometry' => json_encode($geometry, JSON_THROW_ON_ERROR),
            ];
        }

        return $features;
    }

    /**
     * The city and district codes the reference does not know, as `city` or `city/district`.
     *
     * @param  list<array{kind: string, code: string, city_code: string|null, geometry: string}>  $features
     * @return list<string>
     */
    private function unknownCodes(array $features, SourceManager $sources): array
    {
        $context = new SourceContext(config()->string('app.locale'), 'USD');
        $known = [];

        foreach ($sources->reference('source.reference', $context)->source->reference($context)->cities as $city) {
            $known[$city->code] = array_map(fn ($district): string => $district->code, $city->districts);
        }

        $unknown = [];

        foreach ($features as $feature) {
            if ($feature['kind'] === GeoBoundary::CITY && ! array_key_exists($feature['code'], $known)) {
                $unknown[] = $feature['code'];
            }

            if ($feature['kind'] === GeoBoundary::DISTRICT && ! in_array($feature['code'], $known[(string) $feature['city_code']] ?? [], true)) {
                $unknown[] = $feature['city_code'].'/'.$feature['code'];
            }
        }

        return array_values(array_unique($unknown));
    }
}
