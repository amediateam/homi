<?php

use App\Exceptions\Sources\LegacyContractError;
use App\Services\Sources\Data\LandingLive;
use App\Services\Sources\Legacy\Translators\LandingLiveTranslator;
use App\Services\Sources\Legacy\Translators\LandingPinsTranslator;

it('keeps each golden file compatible with its translator', function (string $file, string $deal, int $count): void {
    $fixture = json_decode(file_get_contents(resource_path("fixtures/legacy/landing/{$file}.json")), true, flags: JSON_THROW_ON_ERROR);
    $date = '2026-12-14T10:00:00+00:00';
    $answer = $deal === ''
        ? LandingLiveTranslator::translate($fixture, $date)
        : LandingPinsTranslator::translate($fixture, $deal, $date);

    expect($answer instanceof LandingLive ? $answer->latest : $answer->pins)->toHaveCount($count)
        ->and($answer->generatedAt)->toBe($date);
})->with([['live', '', 6], ['pins-rent', 'rent', 19], ['pins-sale', 'sale', 19]]);

it('reports the required key removed from a golden file', function (string $file, string $deal, string $key): void {
    $fixture = json_decode(file_get_contents(resource_path("fixtures/legacy/landing/{$file}.json")), true, flags: JSON_THROW_ON_ERROR);
    unset($fixture[$key]);
    $date = '2026-12-14T10:00:00+00:00';

    try {
        $deal === '' ? LandingLiveTranslator::translate($fixture, $date) : LandingPinsTranslator::translate($fixture, $deal, $date);
        test()->fail('Expected a contract error.');
    } catch (LegacyContractError $error) {
        expect($error->keys)->toBe([$key])->and($error->path)->toBe("{$file}.json");
    }
})->with([['live', '', 'latest'], ['pins-rent', 'rent', 'medians'], ['pins-sale', 'sale', 'pins']]);
