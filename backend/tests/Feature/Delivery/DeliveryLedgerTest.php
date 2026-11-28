<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\User;
use App\Services\Delivery\Contracts\DeliveredSet;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Listings\ListingPointer;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/*
 * WP-46, step 2 (task `KV-BE-109`): the delivered set. One row per user and listing, whatever radar matched it:
 * `claim()` is an insert that ignores the unique (`user_id`, `listing_number`), true only for the caller that inserted;
 * `release()` removes a claim only while no message exists; `delivered()` answers the subset of the asked numbers.
 * Every method reads and writes the given user's rows only (SEC-REQ-014).
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-29 10:00:00');
    $this->ledger = app(DeliveryLedger::class);
    $this->user = User::factory()->create();
    $this->radar = Radar::factory()->for($this->user)->create();
});

it('claims a listing for a user once: true for the caller that inserted, false afterwards from any radar or origin', function (): void {
    $other = Radar::factory()->for($this->user)->create();
    $pointer = new ListingPointer(100001, 'kvartiry_tashkent', 501);

    expect($this->ledger->claim($this->user, $pointer, $this->radar, DeliveryOrigin::Instant))->toBeTrue()
        ->and($this->ledger->claim($this->user, $pointer, $this->radar, DeliveryOrigin::Instant))->toBeFalse()
        ->and($this->ledger->claim($this->user, $pointer, $other, DeliveryOrigin::Digest))->toBeFalse()
        ->and($this->ledger->claim($this->user, $pointer, null, DeliveryOrigin::Starter))->toBeFalse()
        ->and(RadarDelivery::query()->count())->toBe(1);
});

it('files the claim with its pointer, the first radar, the origin and the time, and no message yet', function (): void {
    $this->ledger->claim($this->user, new ListingPointer(100001, 'kvartiry_tashkent', 501), $this->radar, DeliveryOrigin::Digest);

    $row = RadarDelivery::query()->sole();

    expect($row->user_id)->toBe($this->user->id)
        ->and($row->listing_number)->toBe(100001)
        ->and($row->source_channel)->toBe('kvartiry_tashkent')
        ->and($row->source_post_id)->toBe(501)
        ->and($row->first_radar_id)->toBe($this->radar->id)
        ->and($row->origin)->toBe(DeliveryOrigin::Digest)
        ->and($row->chat_id)->toBeNull()
        ->and($row->message_id)->toBeNull()
        ->and($row->delivered_at->toDateTimeString())->toBe('2026-11-29 10:00:00');
});

it('claims without a radar and without a channel the column cannot hold', function (): void {
    expect($this->ledger->claim($this->user, new ListingPointer(100002, str_repeat('c', 65), 7), null, DeliveryOrigin::Starter))->toBeTrue();

    $row = RadarDelivery::query()->sole();

    expect($row->first_radar_id)->toBeNull()
        ->and($row->source_channel)->toBeNull()
        ->and($row->source_post_id)->toBeNull()
        ->and($row->origin)->toBe(DeliveryOrigin::Starter);
});

it('answers the delivered subset of the asked numbers, in their order', function (): void {
    foreach ([100003, 100001, 100005] as $number) {
        $this->ledger->claim($this->user, new ListingPointer($number, null, null), $this->radar, DeliveryOrigin::Instant);
    }

    expect($this->ledger->delivered($this->user, [100005, 100002, 100001, 100004]))->toBe([100005, 100001])
        ->and($this->ledger->delivered($this->user, [100002]))->toBe([]);
});

it('answers an empty list of numbers without a query', function (): void {
    DB::enableQueryLog();

    expect($this->ledger->delivered($this->user, []))->toBe([])
        ->and(DB::getQueryLog())->toBe([]);
});

it('releases a claim while no message exists, so a later match can deliver', function (): void {
    $pointer = new ListingPointer(100001, null, null);
    $this->ledger->claim($this->user, $pointer, $this->radar, DeliveryOrigin::Instant);

    expect($this->ledger->release($this->user, 100001))->toBeTrue()
        ->and($this->ledger->delivered($this->user, [100001]))->toBe([])
        ->and($this->ledger->claim($this->user, $pointer, $this->radar, DeliveryOrigin::Instant))->toBeTrue()
        ->and($this->ledger->release($this->user, 100009))->toBeFalse();
});

it('never releases a starter claim: only the claims of the radar origins are released', function (DeliveryOrigin $origin, bool $released): void {
    $this->ledger->claim($this->user, new ListingPointer(100001, null, null), $this->radar, $origin);

    expect($this->ledger->release($this->user, 100001))->toBe($released)
        ->and($this->ledger->delivered($this->user, [100001]))->toBe($released ? [] : [100001]);
})->with([
    'instant' => [DeliveryOrigin::Instant, true],
    'digest' => [DeliveryOrigin::Digest, true],
    'starter' => [DeliveryOrigin::Starter, false],
]);

it('attaches the chat and message of the send and keeps the claim once a message exists', function (): void {
    $this->ledger->claim($this->user, new ListingPointer(100001, null, null), $this->radar, DeliveryOrigin::Instant);
    $this->ledger->attachMessage($this->user, 100001, -1009876543210, 4711);

    $row = RadarDelivery::query()->sole();

    expect($row->chat_id)->toBe(-1009876543210)
        ->and($row->message_id)->toBe(4711)
        ->and($this->ledger->release($this->user, 100001))->toBeFalse()
        ->and($this->ledger->delivered($this->user, [100001]))->toBe([100001]);
});

it('never answers with, releases or attaches to the rows of another user', function (): void {
    $other = User::factory()->create();
    $this->ledger->claim($this->user, new ListingPointer(100001, null, null), $this->radar, DeliveryOrigin::Instant);

    expect($this->ledger->delivered($other, [100001]))->toBe([])
        ->and($this->ledger->release($other, 100001))->toBeFalse();

    $this->ledger->attachMessage($other, 100001, 1, 2);

    expect(RadarDelivery::query()->sole()->message_id)->toBeNull()
        ->and($this->ledger->claim($other, new ListingPointer(100001, null, null), null, DeliveryOrigin::Instant))->toBeTrue()
        ->and($this->ledger->delivered($this->user, [100001]))->toBe([100001])
        ->and(RadarDelivery::query()->count())->toBe(2);
});

it('is the delivered set the starter asks (WP-45)', function (): void {
    $this->ledger->claim($this->user, new ListingPointer(100002, null, null), $this->radar, DeliveryOrigin::Starter);

    expect(app(DeliveredSet::class))->toBeInstanceOf(DeliveryLedger::class)
        ->and(app(DeliveredSet::class)->delivered($this->user, [100001, 100002]))->toBe([100002]);
});

it('goes with the user', function (): void {
    $this->ledger->claim($this->user, new ListingPointer(100001, null, null), $this->radar, DeliveryOrigin::Instant);

    $this->user->delete();

    expect(RadarDelivery::query()->count())->toBe(0);
});
