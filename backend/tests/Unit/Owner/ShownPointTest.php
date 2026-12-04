<?php

use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Owner\ShownPoint;
use App\Services\Sources\Data\GeoPoint;
use Tests\TestCase;

/*
 * WP-84, "Location": the shown point is derived from the owner and the 100 m Web-Mercator cell of the true point, 50 …
 * 420 ground metres from the cell's centre, so at most 491 m from the true point; distances are great-circle metres.
 */

uses(TestCase::class);

beforeEach(function (): void {
    config(['owner.shown_point.secret' => str_repeat('k', 32)]);
});

it('keeps every shown point within 491 m of the true point and 50 … 420 m of its cell\'s centre, over Uzbekistan\'s latitudes', function (): void {
    mt_srand(84);
    $distances = [];

    for ($i = 0; $i < 1000; $i++) {
        $true = new GeoPoint(37 + mt_rand() / mt_getrandmax() * 9, 56 + mt_rand() / mt_getrandmax() * 18);
        $shown = ShownPoint::for(mt_rand(1, 50000), $true);
        $fromCentre = ShownPoint::metres(ShownPoint::cellCentre($true), $shown);

        expect($fromCentre)->toBeGreaterThanOrEqual(49.999)->toBeLessThanOrEqual(420.001);
        $distances[] = ShownPoint::metres($true, $shown);
    }

    expect(max($distances))->toBeLessThanOrEqual(491.0)
        ->and(array_sum($distances) / count($distances))->toBeGreaterThanOrEqual(200.0);
});

it('keeps the shown point for a move inside the cell and for every listing of one owner at one point', function (): void {
    $true = new GeoPoint(41.31108, 69.27974);
    $centre = ShownPoint::cellCentre($true);
    $nearby = new GeoPoint($centre->lat + 0.00005, $centre->lon - 0.00005);

    expect(ShownPoint::cellCentre($nearby))->toEqual($centre)
        ->and(ShownPoint::for(7, $nearby))->toEqual(ShownPoint::for(7, $true))
        ->and(ShownPoint::for(7, $true))->toEqual(ShownPoint::for(7, new GeoPoint(41.31108, 69.27974)));
});

it('gives two owners at one point two different shown points, and an attacker\'s drafts in every nearby cell never the victim\'s', function (): void {
    $victim = new GeoPoint(41.28512, 69.20345);
    $shown = ShownPoint::for(1001, $victim);

    expect(ShownPoint::for(1002, $victim))->not->toEqual($shown);

    for ($dy = -10; $dy <= 10; $dy++) {
        for ($dx = -10; $dx <= 10; $dx++) {
            $probe = new GeoPoint($victim->lat + $dy * 0.0007, $victim->lon + $dx * 0.0009);

            expect(ShownPoint::metres(ShownPoint::for(2002, $probe), $shown))->toBeGreaterThan(1.0);
        }
    }
});

it('changes with the secret', function (): void {
    $true = new GeoPoint(41.31108, 69.27974);
    $one = ShownPoint::for(7, $true);
    config(['owner.shown_point.secret' => str_repeat('z', 32)]);

    expect(ShownPoint::for(7, $true))->not->toEqual($one);
});

it('refuses without a secret outside local and testing, and uses the stand-in in testing', function (): void {
    config(['owner.shown_point.secret' => '']);
    ShownPoint::forgetStandInWarning();

    expect(ShownPoint::available())->toBeTrue()
        ->and(ShownPoint::for(7, new GeoPoint(41.3, 69.2)))->toBeInstanceOf(GeoPoint::class);

    app()->detectEnvironment(fn (): string => 'production');

    try {
        expect(ShownPoint::available())->toBeFalse()
            ->and(fn () => ShownPoint::for(7, new GeoPoint(41.3, 69.2)))->toThrow(SourceUnavailable::class);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});
