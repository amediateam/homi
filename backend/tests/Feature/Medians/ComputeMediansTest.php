<?php

use App\Models\ChannelListing;
use App\Models\HarvestedMedian;
use App\Models\SourceChannel;
use App\Services\Owner\MedianBook;
use Illuminate\Support\Facades\Artisan;

use function Pest\Laravel\freezeTime;

it('writes whole prices for districts and the city and leaves a thin group alone', function (): void {
    foreach ([10, 20, 30, 40, 50, 60, 70, 80, 90] as $price) {
        ChannelListing::factory()->sale()->create(['district_code' => $price === 90 ? null : 'chilonzor', 'price_usd' => $price * 1000]);
    }
    expect(Artisan::call('medians:compute'))->toBe(0);
    $district = MedianBook::for('tashkent', 'chilonzor', 2, 'sale');
    $city = MedianBook::for('tashkent', null, 2, 'sale');
    expect($district?->value_usd)->toBe(45000)->and($district?->n)->toBe(8)
        ->and($city?->value_usd)->toBe(50000)->and($city?->n)->toBe(9);

    ChannelListing::query()->where('price_usd', 10000)->update(['price_usd' => 4999]);
    expect(Artisan::call('medians:compute'))->toBe(0);
    expect($district?->district_code)->toBe('chilonzor')
        ->and(MedianBook::for('tashkent', 'chilonzor', 2, 'sale')?->value_usd)->toBe(45000)
        ->and(MedianBook::for('tashkent', null, 2, 'sale')?->value_usd)->toBe(55000)
        ->and(HarvestedMedian::query()->count())->toBe(2);
});

it('counts a flat once and keeps only recent departures, sane prices and eligible slices', function (): void {
    freezeTime();
    $main = ChannelListing::factory()->create();
    ChannelListing::factory()->count(6)->create();
    foreach ([
        ['merged_into_id' => $main->id], ['price_usd' => 49], ['price_usd' => 20001], ['price_usd' => null],
        ['rooms' => null], ['rooms' => 6], ['type' => 'house'], ['deal' => 'rent_daily'],
        ['status' => 'withdrawn', 'left_feed_at' => now()->subDays(60)],
    ] as $fields) {
        ChannelListing::factory()->create($fields);
    }
    expect(Artisan::call('medians:compute'))->toBe(0);
    expect(HarvestedMedian::query()->count())->toBe(0);

    ChannelListing::factory()->withdrawn()->create(['left_feed_at' => now()->subDays(59)]);
    expect(Artisan::call('medians:compute'))->toBe(0);
    expect(MedianBook::for('tashkent', null, 2)?->n)->toBe(8);
});

it('caps each Tashkent scope separately and takes the newest posts only', function (): void {
    config(['matching.medians.min_count' => 3]);
    foreach (['tashkent', 'andijan'] as $city) {
        $channel = SourceChannel::factory()->create();
        foreach ([100, 200, 300, 400, 500] as $price) {
            ChannelListing::factory()->create([
                'city' => $city, 'source_channel_id' => $channel->id, 'price_usd' => $price,
                'district_code' => $price > 300 ? 'b' : 'a', 'posted_at' => now()->addSeconds($price),
            ]);
        }
    }
    expect(Artisan::call('medians:compute'))->toBe(0);
    expect(MedianBook::for('tashkent', 'a', 2)?->value_usd)->toBe(200)
        ->and(MedianBook::for('tashkent', null, 2)?->value_usd)->toBe(400)
        ->and(MedianBook::for('tashkent', null, 2)?->n)->toBe(3)
        ->and(MedianBook::for('andijan', null, 2)?->n)->toBe(5);
});
