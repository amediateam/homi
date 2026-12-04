<?php

use App\Services\Listings\PostedWhenParser;
use Carbon\CarbonImmutable;

/*
 * WP-86 "Cross-source order": the posting time of a listing from its age label, the latest moment the label allows, and
 * from an ISO time.
 */

function postedNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-14 15:20:00', 'Asia/Tashkent');
}

it('reads an age label as the latest moment it allows', function (string $when, string $expected): void {
    $at = PostedWhenParser::parse($when, postedNow());

    expect($at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($at->equalTo(CarbonImmutable::parse($expected, 'Asia/Tashkent')))->toBeTrue()
        ->and($at->utcOffset())->toBe(0);
})->with([
    'сегодня' => ['сегодня', '2026-11-14 15:20:00'],
    'вчера' => ['вчера', '2026-11-14 00:00:00'],
    'на днях' => ['на днях', '2026-11-13 00:00:00'],
    '1 день назад' => ['1 день назад', '2026-11-14 00:00:00'],
    '2 дня назад' => ['2 дня назад', '2026-11-13 00:00:00'],
    '5 дней назад' => ['5 дней назад', '2026-11-10 00:00:00'],
    '0 дней назад' => ['0 дней назад', '2026-11-14 15:20:00'],
    '3 часа назад' => ['3 часа назад', '2026-11-14 12:20:00'],
    '3 ч назад' => ['3 ч назад', '2026-11-14 12:20:00'],
    '1 час назад' => ['1 час назад', '2026-11-14 14:20:00'],
    '5 часов назад' => ['5 часов назад', '2026-11-14 10:20:00'],
    '10 минут назад' => ['10 минут назад', '2026-11-14 15:20:00'],
    '1 минуту назад' => ['1 минуту назад', '2026-11-14 15:20:00'],
    '5 мин назад' => ['5 мин назад', '2026-11-14 15:20:00'],
    'только что' => ['только что', '2026-11-14 15:20:00'],
    'bugun' => ['bugun', '2026-11-14 15:20:00'],
    'kecha' => ['kecha', '2026-11-14 00:00:00'],
    'yaqinda' => ['yaqinda', '2026-11-13 00:00:00'],
    '5 kun oldin' => ['5 kun oldin', '2026-11-10 00:00:00'],
    '3 soat oldin' => ['3 soat oldin', '2026-11-14 12:20:00'],
    '7 daqiqa oldin' => ['7 daqiqa oldin', '2026-11-14 15:20:00'],
    'today' => ['today', '2026-11-14 15:20:00'],
    'yesterday' => ['yesterday', '2026-11-14 00:00:00'],
    'recently' => ['recently', '2026-11-13 00:00:00'],
    '5 days ago' => ['5 days ago', '2026-11-10 00:00:00'],
    '1 day ago' => ['1 day ago', '2026-11-14 00:00:00'],
    '3 hours ago' => ['3 hours ago', '2026-11-14 12:20:00'],
    '1 hour ago' => ['1 hour ago', '2026-11-14 14:20:00'],
    '15 minutes ago' => ['15 minutes ago', '2026-11-14 15:20:00'],
    'in capitals' => ['Вчера', '2026-11-14 00:00:00'],
    'with spaces around' => ['  Вчера ', '2026-11-14 00:00:00'],
    'with a doubled space' => ['5  дней   назад', '2026-11-10 00:00:00'],
    'capitals in Latin' => ['5 DAYS AGO', '2026-11-10 00:00:00'],
]);

it('reads the label in Tashkent whatever the zone of now', function (): void {
    $utc = CarbonImmutable::parse('2026-11-14 10:20:00', 'UTC');

    expect(PostedWhenParser::parse('вчера', $utc)->equalTo(CarbonImmutable::parse('2026-11-14 00:00:00', 'Asia/Tashkent')))->toBeTrue();
});

it('reads the label against the start of the Tashkent day, not the UTC day', function (): void {
    $earlyTashkent = CarbonImmutable::parse('2026-11-14 02:00:00', 'Asia/Tashkent');

    expect(PostedWhenParser::parse('вчера', $earlyTashkent)->equalTo(CarbonImmutable::parse('2026-11-14 00:00:00', 'Asia/Tashkent')))->toBeTrue();
});

it('does not read an unknown form', function (string $when): void {
    expect(PostedWhenParser::parse($when, postedNow()))->toBeNull();
})->with([
    'давно' => ['давно'],
    'empty' => [''],
    'spaces' => ['   '],
    '5 недель назад' => ['5 недель назад'],
    'a number alone' => ['5'],
    'no number' => ['дней назад'],
    'a stray word' => ['вчера вечером'],
    'a date' => ['2026-11-13'],
    'a label with a prefix' => ['Опубликовано вчера'],
]);

it('reads an ISO time, in UTC', function (string $at, string $expected): void {
    $parsed = PostedWhenParser::at($at);

    expect($parsed)->toBeInstanceOf(CarbonImmutable::class)
        ->and($parsed->utcOffset())->toBe(0)
        ->and($parsed->format('Y-m-d H:i:s'))->toBe($expected);
})->with([
    'with +00:00' => ['2026-11-14T07:30:00+00:00', '2026-11-14 07:30:00'],
    'with Z' => ['2026-11-14T07:30:00Z', '2026-11-14 07:30:00'],
    'with +05:00' => ['2026-11-14T12:30:00+05:00', '2026-11-14 07:30:00'],
    'with +0500' => ['2026-11-14T12:30:00+0500', '2026-11-14 07:30:00'],
    'with -03:00' => ['2026-11-14T04:30:00-03:00', '2026-11-14 07:30:00'],
    'with fractions' => ['2026-11-14T07:30:00.250Z', '2026-11-14 07:30:00'],
    'without a zone' => ['2026-11-14T07:30:00', '2026-11-14 02:30:00'],
    'with a space and no zone or seconds' => ['2026-11-14 07:30', '2026-11-14 02:30:00'],
    'without a zone, around the day' => ['2026-11-14T02:00:00', '2026-11-13 21:00:00'],
    'with spaces around' => ['  2026-11-14T07:30:00Z ', '2026-11-14 07:30:00'],
]);

it('does not read what is not an ISO time', function (string $at): void {
    expect(PostedWhenParser::at($at))->toBeNull();
})->with([
    'a letter' => ['x'],
    'impossible parts' => ['2026-13-40T99:99'],
    'empty' => [''],
    'a date alone' => ['2026-11-14'],
    'a label' => ['вчера'],
    'a time with a word after' => ['2026-11-14T07:30:00 UTC'],
]);
