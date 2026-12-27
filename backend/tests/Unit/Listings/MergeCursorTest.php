<?php

use App\Enums\ListingSort;
use App\Services\Listings\MergeCursor;
use App\Services\Sources\Legacy\LegacyFeedCursor;
use Tests\TestCase;

/*
 * WP-86 "Paging and the `m1.` cursor": what the cursor carries, and that `decode()` refuses anything `encode()` did not
 * write — it comes back from the client and its legacy part goes on to legacy.
 */

uses(TestCase::class);

/** An `m1.` cursor around a JSON text of our own making. */
function mergeCursorOf(string $json): string
{
    return MergeCursor::PREFIX.rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
}

it('decodes what it encoded', function (MergeCursor $cursor): void {
    $encoded = $cursor->encode();

    expect($encoded)->toBeString()
        ->and($encoded)->toStartWith('m1.')
        ->and(strlen($encoded))->toBeLessThanOrEqual(512)
        ->and(MergeCursor::decode($encoded))->toEqual($cursor);
})->with([
    'both streams' => [new MergeCursor(ListingSort::New, new LegacyFeedCursor('abc', 3), [1763535600.0, 10000004])],
    'the first legacy page' => [new MergeCursor(ListingSort::Cheap, new LegacyFeedCursor(null, 0), [350.0, 10000001])],
    'legacy ended' => [new MergeCursor(ListingSort::Expensive, null, [900.0, 10000002])],
    'native ended' => [new MergeCursor(ListingSort::Deal, new LegacyFeedCursor('x', 19), null)],
    'no native item yet' => [new MergeCursor(ListingSort::Center, new LegacyFeedCursor('x', 0), [])],
    'both ended' => [new MergeCursor(ListingSort::New, null, null)],
    'a native item without a key' => [new MergeCursor(ListingSort::Deal, null, [null, 10000007])],
    'the native floor' => [new MergeCursor(ListingSort::New, null, [1.5, 10000000])],
    'a negative key' => [new MergeCursor(ListingSort::Deal, null, [-0.25, 10000003])],
    'every sort' => [new MergeCursor(ListingSort::Ppm, new LegacyFeedCursor('p', 99), [null, 12345678])],
]);

it('keeps the legacy state and the native position as written', function (): void {
    $decoded = MergeCursor::decode(new MergeCursor(ListingSort::New, new LegacyFeedCursor('abc', 3), [1763535600.0, 10000004])->encode());

    expect($decoded->sort)->toBe(ListingSort::New)
        ->and($decoded->legacy->state())->toBe(['c' => 'abc', 'o' => 3])
        ->and($decoded->native)->toBe([1763535600.0, 10000004]);
});

it('reads an int key back as a float', function (): void {
    $decoded = MergeCursor::decode(mergeCursorOf('{"s":"cheap","l":null,"n":[600,10000001]}'));

    expect($decoded->native)->toBe([600.0, 10000001]);
});

it('keeps a whole float key a float in the JSON', function (): void {
    $json = base64_decode(strtr(substr(new MergeCursor(ListingSort::Cheap, null, [600.0, 10000001])->encode(), 3), '-_', '+/'));

    expect($json)->toBe('{"s":"cheap","l":null,"n":[600.0,10000001]}');
});

it('gives no cursor when it would be longer than 512 bytes', function (string $char): void {
    $cursor = new MergeCursor(ListingSort::New, new LegacyFeedCursor(str_repeat($char, 256), 0), [1763535600.0, 10000004]);

    expect($cursor->encode())->toBeNull();
})->with([
    'quotes' => ['"'],
    'backslashes' => ['\\'],
]);

it('gives a cursor of the longest plain legacy cursor', function (): void {
    $cursor = new MergeCursor(ListingSort::New, new LegacyFeedCursor(str_repeat('a', 256), 0), null);

    expect($cursor->encode())->toBeString()->and(MergeCursor::decode($cursor->encode()))->toEqual($cursor);
});

it('refuses what it did not write', function (string $cursor): void {
    expect(MergeCursor::decode($cursor))->toBeNull();
})->with([
    'the legacy feed cursor' => [new LegacyFeedCursor('abc', 3)->encode()],
    'another prefix' => ['x1.'.substr(new MergeCursor(ListingSort::New, null, null)->encode(), 3)],
    'no prefix' => [substr(new MergeCursor(ListingSort::New, null, null)->encode(), 3)],
    'a prefix in capitals' => ['M1.'.substr(new MergeCursor(ListingSort::New, null, null)->encode(), 3)],
    'empty' => [''],
    'the prefix alone' => ['m1.'],
    'garbage' => ['garbage'],
    'garbage after the prefix' => ['m1.!!!'],
    'a plus' => ['m1.eyJzIjoibmV3In0+'],
    'a slash' => ['m1.eyJzIjoibmV3In0/'],
    'padding' => ['m1.eyJzIjoibmV3In0='],
    'a space' => ['m1.eyJz IjoibmV3In0'],
    'not base64' => ['m1.a'],
    'not JSON' => [mergeCursorOf('hello')],
    'a JSON scalar' => [mergeCursorOf('5')],
    'a JSON string' => [mergeCursorOf('"new"')],
    'longer than 512 bytes' => ['m1.'.str_repeat('A', 510)],
    'a key missing' => [mergeCursorOf('{"s":"new","l":null}')],
    'a key replaced' => [mergeCursorOf('{"s":"new","l":null,"x":null}')],
    'an extra key' => [mergeCursorOf('{"s":"new","l":null,"n":null,"x":1}')],
    'a list' => [mergeCursorOf('["new",null,null]')],
    'an unknown sort' => [mergeCursorOf('{"s":"bogus","l":null,"n":null}')],
    'a sort that is not a string' => [mergeCursorOf('{"s":5,"l":null,"n":null}')],
    'a null sort' => [mergeCursorOf('{"s":null,"l":null,"n":null}')],
    'legacy at the offset limit' => [mergeCursorOf('{"s":"new","l":{"c":"abc","o":100},"n":null}')],
    'legacy with an empty cursor' => [mergeCursorOf('{"s":"new","l":{"c":"","o":0},"n":null}')],
    'legacy with a negative offset' => [mergeCursorOf('{"s":"new","l":{"c":"abc","o":-1},"n":null}')],
    'legacy with a text offset' => [mergeCursorOf('{"s":"new","l":{"c":"abc","o":"1"},"n":null}')],
    'legacy with a key missing' => [mergeCursorOf('{"s":"new","l":{"c":"abc"},"n":null}')],
    'legacy that is not an object' => [mergeCursorOf('{"s":"new","l":"abc","n":null}')],
    'legacy that is an empty list' => [mergeCursorOf('{"s":"new","l":[],"n":null}')],
    'a number of zero' => [mergeCursorOf('{"s":"new","l":null,"n":[1.0,0]}')],
    'a negative number' => [mergeCursorOf('{"s":"new","l":null,"n":[1.0,-1]}')],
    'a native position of three' => [mergeCursorOf('{"s":"new","l":null,"n":[1.0,10000001,5]}')],
    'a native position of one' => [mergeCursorOf('{"s":"new","l":null,"n":[10000001]}')],
    'a native position that is an object' => [mergeCursorOf('{"s":"new","l":null,"n":{"a":1.0,"b":10000001}}')],
    'a native position that is a string' => [mergeCursorOf('{"s":"new","l":null,"n":"x"}')],
    'a native position that is a number' => [mergeCursorOf('{"s":"new","l":null,"n":5}')],
    'a text key' => [mergeCursorOf('{"s":"new","l":null,"n":["1.0",10000001]}')],
    'a key that is not finite' => [mergeCursorOf('{"s":"new","l":null,"n":[1e999,10000001]}')],
    'a bool key' => [mergeCursorOf('{"s":"new","l":null,"n":[true,10000001]}')],
    'a text number' => [mergeCursorOf('{"s":"new","l":null,"n":[1.0,"10000001"]}')],
    'a float number' => [mergeCursorOf('{"s":"new","l":null,"n":[1.0,10000001.5]}')],
    'a null number' => [mergeCursorOf('{"s":"new","l":null,"n":[1.0,null]}')],
]);

it('resumes at a channel listing, whose number is below the owners\' (WP-103)', function (): void {
    expect(MergeCursor::decode(mergeCursorOf('{"s":"new","l":null,"n":[1.0,1000001]}'))?->native)->toBe([1.0, 1_000_001]);
});
