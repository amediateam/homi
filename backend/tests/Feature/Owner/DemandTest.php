<?php

use App\Models\HarvestedMedian;
use App\Models\Radar;
use App\Models\User;
use App\Services\Delivery\FilterSetRegistry;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

/*
 * WP-84 part B, "Harvested medians and demand" (DEC-84, DEV-063, DEC-51): `GET /owner/demand` counts the active radars
 * whose filter set takes the flat — exact from 5, `few` for 1 … 4, never the number — answers 0 while radars are off,
 * caches the answer five minutes per city, district, rooms, room and 50-USD band, and gives the usual price ± 10 %
 * around the harvested median.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-04 09:00:00');
    config(['radar.creation_enabled' => true]);
    Sanctum::actingAs(User::factory()->create(), ['app:read']);
});

/**
 * Active radars with these filters over the factory's defaults (Tashkent long rent), each of its own user, with their
 * filter set as `SyncFilterSet` writes it.
 *
 * @param  array<string, mixed>  $filters
 */
function demandRadars(int $count, array $filters, bool $active = true): void
{
    for ($i = 0; $i < $count; $i++) {
        $radar = Radar::factory()->filters($filters)->create($active ? [] : ['active' => false]);
        app(FilterSetRegistry::class)->sync($radar);
    }
}

/** @return list<string> the statements that read `radars` or `radar_filter_sets` while the closure runs */
function demandRadarReads(Closure $run): array
{
    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (preg_match('/\bradars?\b|radar_filter_sets/', $query->sql) === 1) {
            $reads[] = $query->sql;
        }
    });
    $run();

    return $reads;
}

const DEMAND_FLAT = '/api/v1/owner/demand?city=tashkent&district=yunusobod&rooms=2&price=600&currency=USD';

it('counts five matching radars exactly and leaves out the one that does not match', function (): void {
    demandRadars(3, ['rooms_min' => 2, 'price_max' => 700]);
    demandRadars(2, ['districts' => ['yunusobod'], 'price_max' => 650]);
    demandRadars(1, ['price_max' => 500]);

    $this->getJson(DEMAND_FLAT)->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data', ['count' => 5, 'few' => false, 'usual_low_usd' => null, 'usual_high_usd' => null]);
});

it('says few for two matching radars, and neither the answer nor a log line holds the 2', function (): void {
    demandRadars(2, ['price_max' => 700]);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.json_encode($message->context);
    });

    $answer = $this->getJson(DEMAND_FLAT)->assertOk()
        ->assertJsonPath('data', ['count' => null, 'few' => true, 'usual_low_usd' => null, 'usual_high_usd' => null]);

    expect(json_encode($answer->json('data')))->not->toContain('2')
        ->and(implode("\n", $logged))->not->toContain('2');
});

it('answers 0, never few, without a matching radar; a paused one, another city and a polygon never count', function (): void {
    demandRadars(5, ['price_max' => 700], active: false);
    demandRadars(5, ['city' => 'samarkand', 'price_max' => 700]);
    demandRadars(5, ['price_max' => 700, 'polygon' => [[41.3, 69.2], [41.4, 69.2], [41.4, 69.3]]]);

    $this->getJson(DEMAND_FLAT)->assertOk()->assertJsonPath('data.count', 0)->assertJsonPath('data.few', false);
});

it('counts a radar of the whole region for a flat in the city inside it, and not a radar of its districts (DEC-156)', function (): void {
    demandRadars(3, ['city' => 'andijan_region', 'price_max' => 700]);
    demandRadars(2, ['city' => 'andijan', 'price_max' => 700]);
    demandRadars(4, ['city' => 'andijan_region', 'districts' => ['asaka'], 'price_max' => 700]);

    $this->getJson('/api/v1/owner/demand?city=andijan&rooms=2&price=600&currency=USD')->assertOk()->assertJsonPath('data.count', 5);
});

it('answers 0 while radars are off and reads no radar', function (): void {
    demandRadars(6, ['price_max' => 700]);
    config(['radar.creation_enabled' => false]);

    $reads = demandRadarReads(fn () => $this->getJson(DEMAND_FLAT)->assertOk()->assertJsonPath('data.count', 0)->assertJsonPath('data.few', false));

    expect($reads)->toBe([]);
});

it('caches the answer five minutes per band of 50 USD: a second call within them reads no radar', function (): void {
    demandRadars(5, ['price_max' => 700]);
    $this->getJson(DEMAND_FLAT)->assertJsonPath('data.count', 5);
    demandRadars(2, ['price_max' => 700]);

    $this->travel(4)->minutes();
    $reads = demandRadarReads(fn () => $this->getJson(str_replace('price=600', 'price=649', DEMAND_FLAT))->assertJsonPath('data.count', 5));
    expect($reads)->toBe([]);

    $this->getJson(str_replace('price=600', 'price=650', DEMAND_FLAT))->assertJsonPath('data.count', 7);

    $this->travel(61)->seconds();
    $this->getJson(DEMAND_FLAT)->assertJsonPath('data.count', 7);
});

it('matches the band\'s lower bound, so every price of a band has one answer', function (): void {
    demandRadars(5, ['price_min' => 620]);

    $this->getJson(str_replace('price=600', 'price=640', DEMAND_FLAT))->assertJsonPath('data.count', 0);
    $this->getJson(str_replace('price=600', 'price=650', DEMAND_FLAT))->assertJsonPath('data.count', 5);
});

it('converts a UZS price at the reference rate', function (): void {
    demandRadars(5, ['price_min' => 550, 'price_max' => 650]);

    $this->getJson('/api/v1/owner/demand?city=tashkent&rooms=2&price=7680000&currency=UZS')->assertJsonPath('data.count', 5);
    $this->getJson('/api/v1/owner/demand?city=tashkent&rooms=2&price=600&currency=UZS')->assertJsonPath('data.count', 0);
});

it('counts a room as one room and only for the radars that look for rooms', function (): void {
    demandRadars(5, ['types' => ['room'], 'rooms_max' => 1]);
    demandRadars(5, ['types' => ['apartment'], 'rooms_max' => 1]);

    $this->getJson('/api/v1/owner/demand?city=tashkent&room=1')->assertJsonPath('data.count', 5);
});

it('gives the usual price ± 10 % around the harvested median, the city\'s without a district row, none for a room or without rooms', function (): void {
    HarvestedMedian::factory()->create(['district_code' => 'yunusobod', 'rooms' => 2, 'value_usd' => 672]);
    HarvestedMedian::factory()->create(['district_code' => '', 'rooms' => 2, 'value_usd' => 600]);
    HarvestedMedian::factory()->create(['district_code' => '', 'rooms' => 1, 'value_usd' => 400]);

    $this->getJson(DEMAND_FLAT)->assertJsonPath('data.usual_low_usd', 605)->assertJsonPath('data.usual_high_usd', 739);
    $this->getJson('/api/v1/owner/demand?city=tashkent&district=chilonzor&rooms=2')->assertJsonPath('data.usual_low_usd', 540)->assertJsonPath('data.usual_high_usd', 660);
    $this->getJson('/api/v1/owner/demand?city=tashkent&room=1')->assertJsonPath('data.usual_low_usd', null)->assertJsonPath('data.usual_high_usd', null);
    $this->getJson('/api/v1/owner/demand?city=tashkent')->assertJsonPath('data.usual_low_usd', null)->assertJsonPath('data.usual_high_usd', null);
    $this->getJson('/api/v1/owner/demand?city=nowhere&rooms=2')->assertOk()->assertJsonPath('data', ['count' => 0, 'few' => false, 'usual_low_usd' => null, 'usual_high_usd' => null]);
});

it('never counts the caller\'s own radars, so he cannot pad the count to read a small one', function (): void {
    $caller = User::factory()->create();
    Sanctum::actingAs($caller, ['app:read']);
    demandRadars(2, ['price_max' => 700]);

    foreach ([700, 800, 900] as $max) {
        $radar = Radar::factory()->for($caller)->filters(['price_max' => $max])->create();
        app(FilterSetRegistry::class)->sync($radar);
    }

    $this->getJson(DEMAND_FLAT)->assertJsonPath('data.count', null)->assertJsonPath('data.few', true);
});

it('answers 0 for a city no active radar searches and keeps no answer of it, and bands a price above the plausible rent as the top one', function (): void {
    demandRadars(5, ['price_max' => 700]);
    $this->getJson(DEMAND_FLAT)->assertJsonPath('data.count', 5);
    $written = [];
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written): void {
        $written[] = $event->key;
    });

    $this->getJson(str_replace('city=tashkent', 'city=nowhere', DEMAND_FLAT))->assertJsonPath('data.count', 0);
    expect($written)->toBe([]);

    $this->getJson(str_replace('price=600', 'price=10000', DEMAND_FLAT))->assertJsonPath('data.count', 0);
    $this->getJson(str_replace('price=600', 'price=99999999', DEMAND_FLAT))->assertJsonPath('data.count', 0);
    expect($written)->toHaveCount(1);
});
