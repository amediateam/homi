<?php

use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;

/*
 * WP-51, unit row 12: the grammar `k1:<action>[:<arg>]{0,4}`, at most 64 bytes. Every shape of the registry of
 * actions, with its longest arguments, round-trips and fits; anything else decodes to null. Plain values only.
 */

const CODEC_ULID = '01JF3Z8Q4W5E6R7T8Y9U0I1O2P';
const CODEC_MAX_NUMBER = PHP_INT_MAX;

/** @return array<string, list<string>> every registered shape with its longest arguments */
function codecRegisteredShapes(): array
{
    $number = CallbackCodec::toBase36(CODEC_MAX_NUMBER);

    return [
        'lg' => ['lg', 'uz'],
        'nw' => ['nw'],
        'wz step' => ['wz', 'a1b2c3', 's3', 'any'],
        'wz relax' => ['wz', 'a1b2c3', 'rx', 'with_agents_and_owners_ab'],
        'wz district' => ['wz', 'a1b2c3', 'ds', CallbackCodec::toBase36(CODEC_MAX_NUMBER)],
        'tp' => ['tp', CODEC_ULID, 'dg'],
        'ln' => ['ln', $number, 'n', CODEC_ULID],
        'fl' => ['fl', CallbackCodec::toBase36(999_999)],
        'cd hide' => ['cd', $number, 'hc', CODEC_ULID],
        'cd fav' => ['cd', $number, 'fv', '1'],
        'sb' => ['sb', CODEC_ULID, 'rr', CODEC_ULID],
        'fp' => ['fp', 'w', 'ot'],
        'st' => ['st', 'q', CallbackCodec::toBase36(2359)],
        'nop' => ['nop'],
        'ow' => ['ow', 'rmy'],
        'pv' => ['pv', 'dln'],
        'rq' => ['rq', CODEC_ULID, 'ud'],
        'mo' => ['mo', CODEC_ULID, 'hdy'],
    ];
}

it('round-trips every registered shape within 64 bytes', function (array $shape): void {
    [$action, $args] = [$shape[0], array_slice($shape, 1)];
    $data = CallbackCodec::encode($action, ...$args);

    expect(strlen($data))->toBeLessThanOrEqual(64)
        ->and($data)->toStartWith('k1:'.$action)
        ->and(CallbackCodec::decode($data))->toEqual(new CallbackPayload($action, $args));
})->with(fn (): array => array_map(fn (array $shape): array => [$shape], codecRegisteredShapes()));

it('decodes nothing that is not the grammar', function (string $data): void {
    expect(CallbackCodec::decode($data))->toBeNull();
})->with([
    'garbage' => ['garbage'],
    'empty' => [''],
    'legacy' => ['noop:1'],
    'another version' => ['k2:cd:abc:fv:1'],
    'upper-case action' => ['k1:CD:abc'],
    'action too short' => ['k1:c'],
    'action too long' => ['k1:abcde'],
    'five arguments' => ['k1:cd:a:b:c:d:e'],
    'empty argument' => ['k1:cd::fv'],
    'trailing separator' => ['k1:cd:abc:'],
    'argument too long' => ['k1:cd:'.str_repeat('a', 27)],
    'foreign character' => ['k1:cd:abc def'],
    'Cyrillic' => ['k1:cd:аbc'],
    'newline' => ["k1:cd:abc\n"],
    '65 bytes' => ['k1:sb:'.str_repeat('a', 26).':'.str_repeat('b', 26).':abcde'],
    'truncated' => ['k1:'],
]);

it('refuses to encode what it would not decode', function (string $action, array $args): void {
    expect(fn () => CallbackCodec::encode($action, ...$args))->toThrow(InvalidArgumentException::class);
})->with([
    'upper-case action' => ['CD', []],
    'five arguments' => ['cd', ['a', 'b', 'c', 'd', 'e']],
    'separator in an argument' => ['cd', ['a:b']],
    'empty argument' => ['cd', ['']],
    '65 bytes' => ['sb', [str_repeat('a', 26), str_repeat('b', 26), 'abcdef']],
]);

it('counts the 64 bytes exactly', function (): void {
    $sixtyFour = 'k1:sb:'.str_repeat('a', 26).':'.str_repeat('b', 26).':abcd';

    expect(strlen($sixtyFour))->toBe(64)
        ->and(CallbackCodec::decode($sixtyFour))->not->toBeNull()
        ->and(CallbackCodec::decode($sixtyFour.'e'))->toBeNull();
});

it('writes numbers in base 36 both ways', function (int $number, string $base36): void {
    expect(CallbackCodec::toBase36($number))->toBe($base36)
        ->and(CallbackCodec::fromBase36($base36))->toBe($number);
})->with([[0, '0'], [35, 'z'], [36, '10'], [100012, '2564'], [PHP_INT_MAX, '1y2p0ij32e8e7']]);

it('reads no base-36 value that is not one', function (string $value): void {
    expect(CallbackCodec::fromBase36($value))->toBeNull();
})->with(['', 'A1', '-1', '1y2p0ij32e8e8', 'zzzzzzzzzzzzzz', '01', ' 1']);

it('refuses a negative number', function (): void {
    expect(fn () => CallbackCodec::toBase36(-1))->toThrow(InvalidArgumentException::class);
});
