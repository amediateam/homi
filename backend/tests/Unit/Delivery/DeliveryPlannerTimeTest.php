<?php

use App\Enums\Delivery\OutboxKind;
use App\Enums\RadarMode;
use App\Services\Delivery\DeliveryPlanner;
use App\Services\Identity\DigestSchedule;
use App\Services\Identity\QuietWindow;
use Carbon\CarbonImmutable;

/*
 * WP-46, step 3 (task `KV-BE-110`, `15` §3.10): the planner's time rule, a pure function of the radar's mode, the
 * user's quiet window and digest hours, the default digest hours and the moment of the match. Asia/Tashkent wall
 * clock (UTC+5 all year, read through the zone name), the answer in UTC. An instant match outside quiet hours leaves
 * at once, inside them at the window's end (`quiet_hold`); a digest match at the next digest hour at or after the
 * moment, moved to the window's end when that hour is quiet. Every case runs under the process time zones `UTC` and
 * `Asia/Tashkent`, and the clock is frozen far away, so nothing reads it.
 */

beforeEach(function (): void {
    $this->processZone = date_default_timezone_get();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2001-01-01 00:00:00', 'UTC'));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    date_default_timezone_set($this->processZone);
});

/**
 * The kind and the UTC release time of a match at a UTC instant, as `[kind, ISO-8601]`, computed under a process zone.
 *
 * @param  array{0: int, 1: int}|null  $quiet
 * @param  list<int>  $digest
 * @param  list<int>  $defaultDigest
 * @return array{0: string, 1: string, 2: string}
 */
function plannedRelease(string $processZone, RadarMode $mode, ?array $quiet, array $digest, string $matchedUtc, array $defaultDigest = [9]): array
{
    date_default_timezone_set($processZone);
    $release = DeliveryPlanner::release(
        $mode,
        $quiet === null ? QuietWindow::off() : QuietWindow::fromHours($quiet[0], $quiet[1]),
        DigestSchedule::fromHours($digest),
        $defaultDigest,
        CarbonImmutable::parse($matchedUtc, 'UTC'),
    );

    return [$release['kind']->value, $release['release_at']->toIso8601ZuluString(), $release['release_at']->getTimezone()->getName()];
}

it('holds an instant match over the quiet presets and lets it go at their boundaries', function (array $quiet, string $matchedUtc, string $kind, string $releaseUtc, string $processZone): void {
    expect(plannedRelease($processZone, RadarMode::Instant, $quiet, [9], $matchedUtc))->toBe([$kind, $releaseUtc, 'UTC']);
})->with([
    '22–08 one second before the start' => [[22, 8], '2026-11-27 16:59:59', 'instant', '2026-11-27T16:59:59Z'],
    '22–08 at the start' => [[22, 8], '2026-11-27 17:00:00', 'quiet_hold', '2026-11-28T03:00:00Z'],
    '22–08 one second before the end' => [[22, 8], '2026-11-28 02:59:59', 'quiet_hold', '2026-11-28T03:00:00Z'],
    '22–08 at the end' => [[22, 8], '2026-11-28 03:00:00', 'instant', '2026-11-28T03:00:00Z'],
    '23–08 one second before the start' => [[23, 8], '2026-11-27 17:59:59', 'instant', '2026-11-27T17:59:59Z'],
    '23–08 at the start' => [[23, 8], '2026-11-27 18:00:00', 'quiet_hold', '2026-11-28T03:00:00Z'],
    '23–08 one second before the end' => [[23, 8], '2026-11-28 02:59:59', 'quiet_hold', '2026-11-28T03:00:00Z'],
    '23–08 at the end' => [[23, 8], '2026-11-28 03:00:00', 'instant', '2026-11-28T03:00:00Z'],
    '00–09 one second before the start' => [[0, 9], '2026-11-27 18:59:59', 'instant', '2026-11-27T18:59:59Z'],
    '00–09 at the start' => [[0, 9], '2026-11-27 19:00:00', 'quiet_hold', '2026-11-28T04:00:00Z'],
    '00–09 one second before the end' => [[0, 9], '2026-11-28 03:59:59', 'quiet_hold', '2026-11-28T04:00:00Z'],
    '00–09 at the end' => [[0, 9], '2026-11-28 04:00:00', 'instant', '2026-11-28T04:00:00Z'],
    '23–07 one second before the start' => [[23, 7], '2026-11-27 17:59:59', 'instant', '2026-11-27T17:59:59Z'],
    '23–07 at the start' => [[23, 7], '2026-11-27 18:00:00', 'quiet_hold', '2026-11-28T02:00:00Z'],
    '23–07 one second before the end' => [[23, 7], '2026-11-28 01:59:59', 'quiet_hold', '2026-11-28T02:00:00Z'],
    '23–07 at the end' => [[23, 7], '2026-11-28 02:00:00', 'instant', '2026-11-28T02:00:00Z'],
    'a window of the day, 10–18, inside' => [[10, 18], '2026-11-27 06:00:00', 'quiet_hold', '2026-11-27T13:00:00Z'],
])->with(['UTC', 'Asia/Tashkent']);

it('sends an instant match at once without quiet hours', function (string $matchedUtc, string $processZone): void {
    expect(plannedRelease($processZone, RadarMode::Instant, null, [9], $matchedUtc))->toBe(['instant', CarbonImmutable::parse($matchedUtc, 'UTC')->toIso8601ZuluString(), 'UTC']);
})->with([
    'in the Tashkent night' => ['2026-11-27 20:00:00'],
    'at Tashkent midnight' => ['2026-11-27 19:00:00'],
    'in the Tashkent day' => ['2026-11-27 07:30:00'],
])->with(['UTC', 'Asia/Tashkent']);

it('sends a digest match at the next digest hour at or after the match', function (array $digest, string $matchedUtc, string $releaseUtc, string $processZone): void {
    expect(plannedRelease($processZone, RadarMode::Digest, null, $digest, $matchedUtc))->toBe(['digest', $releaseUtc, 'UTC']);
})->with([
    '09 one second before the hour' => [[9], '2026-11-27 03:59:59', '2026-11-27T04:00:00Z'],
    '09 at the hour' => [[9], '2026-11-27 04:00:00', '2026-11-27T04:00:00Z'],
    '09 one second after the hour' => [[9], '2026-11-27 04:00:01', '2026-11-28T04:00:00Z'],
    '09,19 in the morning' => [[9, 19], '2026-11-27 05:00:00', '2026-11-27T14:00:00Z'],
    '09,19 just after the evening slot' => [[9, 19], '2026-11-27 14:00:01', '2026-11-28T04:00:00Z'],
    '09,19 one second before the Tashkent midnight' => [[9, 19], '2026-11-27 18:59:59', '2026-11-28T04:00:00Z'],
    '09,19 at the Tashkent midnight, the same slot' => [[9, 19], '2026-11-27 19:00:00', '2026-11-28T04:00:00Z'],
    '12,20 before noon' => [[12, 20], '2026-11-27 06:59:59', '2026-11-27T07:00:00Z'],
    '12,20 after noon' => [[12, 20], '2026-11-27 07:00:01', '2026-11-27T15:00:00Z'],
    '12,20 after the evening slot' => [[12, 20], '2026-11-27 15:00:01', '2026-11-28T07:00:00Z'],
    '19 before the slot' => [[19], '2026-11-27 13:59:59', '2026-11-27T14:00:00Z'],
    '19 one second before the next-day wrap' => [[19], '2026-11-27 18:59:59', '2026-11-28T14:00:00Z'],
    '19 at the next-day wrap, 19:00 UTC' => [[19], '2026-11-27 19:00:00', '2026-11-28T14:00:00Z'],
])->with(['UTC', 'Asia/Tashkent']);

it('moves a digest hour that lies in quiet hours to the end of the window', function (array $quiet, array $digest, string $matchedUtc, string $releaseUtc, string $processZone): void {
    expect(plannedRelease($processZone, RadarMode::Digest, $quiet, $digest, $matchedUtc))->toBe(['digest', $releaseUtc, 'UTC']);
})->with([
    'quiet 22–08, digest 20: 20:00 Tashkent is outside, 15:00 UTC' => [[22, 8], [20], '2026-11-27 05:00:00', '2026-11-27T15:00:00Z'],
    'quiet 23–08, digest 07 is quiet: the window end' => [[23, 8], [7], '2026-11-27 05:00:00', '2026-11-28T03:00:00Z'],
    'quiet 23–08, digest 23 is the first quiet hour' => [[23, 8], [23], '2026-11-27 05:00:00', '2026-11-28T03:00:00Z'],
    'quiet 00–09, digest 09 is the first hour after it' => [[0, 9], [9], '2026-11-27 20:00:00', '2026-11-28T04:00:00Z'],
    'quiet 23–08, a match in the night waits for 09' => [[23, 8], [9], '2026-11-27 20:00:00', '2026-11-28T04:00:00Z'],
    'quiet 23–08, digest 07 and 19: the morning hour moves, the evening one stays' => [[23, 8], [7, 19], '2026-11-27 20:00:00', '2026-11-28T03:00:00Z'],
])->with(['UTC', 'Asia/Tashkent']);

it('uses the default digest hours it is given when the user has none', function (array $default, string $releaseUtc, string $processZone): void {
    expect(plannedRelease($processZone, RadarMode::Digest, null, [], '2026-11-27 05:00:00', $default))->toBe(['digest', $releaseUtc, 'UTC']);
})->with([
    'the default 09' => [[9], '2026-11-28T04:00:00Z'],
    'another default, 12' => [[12], '2026-11-27T07:00:00Z'],
])->with(['UTC', 'Asia/Tashkent']);

it('sends a digest match at once when neither the user nor the default has a digest hour', function (): void {
    expect(plannedRelease('UTC', RadarMode::Digest, null, [], '2026-11-27 05:00:00', []))->toBe(['digest', '2026-11-27T05:00:00Z', 'UTC']);
});

it('gives the same answers under both process time zones', function (): void {
    $cases = [
        [RadarMode::Instant, [23, 8], [9], '2026-11-27 18:00:00'],
        [RadarMode::Digest, [22, 8], [20], '2026-11-27 05:00:00'],
        [RadarMode::Digest, null, [9, 19], '2026-11-27 19:00:00'],
    ];

    $answers = fn (string $zone): array => array_map(fn (array $case): array => plannedRelease($zone, ...$case), $cases);

    expect($answers('UTC'))->toBe($answers('Asia/Tashkent'));
});

it('names the kinds of the outbox', function (): void {
    expect(array_map(fn (OutboxKind $kind): string => $kind->value, OutboxKind::cases()))->toBe(['instant', 'quiet_hold', 'digest']);
});
