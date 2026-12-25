<?php

namespace App\Console\Commands\Reference;

use App\Models\ExchangeRate;
use App\Models\ReferenceArea;
use App\Models\ReferenceCity;
use App\Services\Reference\ReferenceFile;
use App\Services\Sources\Native\NativeReferenceSource;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writes the committed reference data into the database (WP-96), in one transaction and as often as wanted: the file is
 * the truth for cities, districts and zones, so what it no longer names is removed. The dollar rate of the file is only
 * a first value: it never replaces a stored rate of the same or a later day. The deploy runs it after the migrations.
 */
#[Signature('reference:load')]
#[Description('Load the committed cities, districts, zones and the first dollar rate into the database.')]
final class LoadReference extends Command
{
    public function handle(ReferenceFile $file, Repository $cache): int
    {
        try {
            // Everything is read and checked before the first write.
            $cities = $file->cities();
            $rate = $file->rate();

            foreach (['ru', 'uz', 'en'] as $locale) {
                $file->directories($locale);
            }
        } catch (InvalidArgumentException $invalid) {
            $this->error('Nothing loaded: '.$invalid->getMessage());

            return self::FAILURE;
        }

        DB::transaction(function () use ($cities, $rate): void {
            foreach ($cities as $position => $city) {
                $row = ReferenceCity::query()->updateOrCreate(['code' => $city['code']], [
                    ...self::names($city['names']),
                    'lat' => $city['lat'],
                    'lon' => $city['lon'],
                    'zoom' => $city['zoom'],
                    'is_region' => $city['is_region'],
                    'has_metro' => $city['has_metro'],
                    'price_presets' => $city['price_presets'],
                    'position' => $position,
                ]);

                $row->areas()->delete();

                foreach ([ReferenceArea::DISTRICT => $city['districts'], ReferenceArea::ZONE => $city['zones']] as $kind => $areas) {
                    foreach ($areas as $order => $area) {
                        $row->areas()->create([...self::names($area['names']), 'kind' => $kind, 'code' => $area['code'], 'position' => $order]);
                    }
                }
            }

            ReferenceCity::query()->whereNotIn('code', array_column($cities, 'code'))->delete();

            $stored = ExchangeRate::query()->where('currency', ExchangeRate::USD)->lockForUpdate()->first();

            if ($stored === null) {
                ExchangeRate::query()->create(['currency' => ExchangeRate::USD, 'rate' => $rate['usd_uzs'], 'rated_on' => $rate['date']]);
            } elseif ($stored->rated_on->toDateString() < $rate['date']) {
                $stored->update(['rate' => $rate['usd_uzs'], 'rated_on' => $rate['date']]);
            }
        });

        NativeReferenceSource::forget($cache);
        $this->info(count($cities).' cities loaded.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $names
     * @return array{name_ru: string, name_uz: string, name_en: string}
     */
    private static function names(array $names): array
    {
        return ['name_ru' => $names['ru'], 'name_uz' => $names['uz'], 'name_en' => $names['en']];
    }
}
