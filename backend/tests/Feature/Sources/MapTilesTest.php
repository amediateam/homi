<?php

use App\Support\MapTiles;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Tests\Support\EnvOverride;

/*
 * MAP_TILES_URL (`config/maps.php`): only an address the Mini App can read leaves the API; anything else counts as
 * blank, with one warning an hour that never repeats the value.
 */

beforeEach(function (): void {
    $this->freezeTime();
    $this->warnings = new ArrayObject;
    Log::listen(function (MessageLogged $entry): void {
        if (str_starts_with($entry->message, 'maps.tiles.invalid')) {
            $this->warnings[] = $entry->level.' '.$entry->message.' '.json_encode($entry->context, JSON_UNESCAPED_SLASHES);
        }
    });
});

it('takes a .pmtiles file and a tile template over https, trimmed, without a warning', function (string $configured, string $url): void {
    config(['maps.tiles_url' => $configured]);

    expect(MapTiles::url())->toBe($url)
        ->and($this->warnings)->toHaveCount(0);
})->with([
    'a file' => ['https://cdn.homi.test/tiles/uz.pmtiles', 'https://cdn.homi.test/tiles/uz.pmtiles'],
    'a file with a version' => ['https://cdn.homi.test/tiles/uz.pmtiles?v=2', 'https://cdn.homi.test/tiles/uz.pmtiles?v=2'],
    'a template' => ['https://tiles.homi.test/{z}/{x}/{y}.mvt', 'https://tiles.homi.test/{z}/{x}/{y}.mvt'],
    'spaces around it' => ["  https://cdn.homi.test/tiles/uz.pmtiles\n", 'https://cdn.homi.test/tiles/uz.pmtiles'],
]);

it('is configured by MAP_TILES_URL, as the template names it', function (): void {
    $config = EnvOverride::with('MAP_TILES_URL', 'https://cdn.homi.test/uz.pmtiles', fn (): array => require config_path('maps.php'));

    expect($config['tiles_url'])->toBe('https://cdn.homi.test/uz.pmtiles')
        ->and((string) file_get_contents(base_path('.env.example')))->toMatch('/^MAP_TILES_URL=$/m');
});

it('answers null for a blank address, without a warning', function (?string $configured): void {
    config(['maps.tiles_url' => $configured]);

    expect(MapTiles::url())->toBeNull()
        ->and($this->warnings)->toHaveCount(0);
})->with(['unset' => [null], 'empty' => [''], 'spaces' => ['  ']]);

it('answers null for an address the Mini App cannot read or must not show, and warns once an hour without the value', function (string $configured): void {
    config(['maps.tiles_url' => $configured]);

    expect(MapTiles::url())->toBeNull()
        ->and(MapTiles::url())->toBeNull()
        ->and($this->warnings)->toHaveCount(1)
        ->and($this->warnings[0])->toStartWith('warning ')->not->toContain($configured)->not->toContain('homi.test');

    $this->travel(61)->minutes();

    expect(MapTiles::url())->toBeNull()
        ->and($this->warnings)->toHaveCount(2);
})->with([
    'http' => ['http://cdn.homi.test/uz.pmtiles'],
    'credentials' => ['https://user:synthetic@cdn.homi.test/uz.pmtiles'],
    'a raster image' => ['https://cdn.homi.test/tiles/0/0/0.png'],
    'a bare host' => ['cdn.homi.test'],
    'a file name inside a query' => ['https://cdn.homi.test/tiles?file=uz.pmtiles.bak'],
    'two addresses' => ['https://cdn.homi.test/a.pmtiles https://cdn.homi.test/b.pmtiles'],
]);
