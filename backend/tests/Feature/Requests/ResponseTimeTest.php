<?php

use App\Enums\ContactRequestStatus;
use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Requests\ResponseTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "What the owner sees": `ResponseTime::forOwner()` is the median of `answered_at − created_at` in minutes over
 * the owner's last 20 answered requests, `null` below three, cached for ten minutes per owner.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    Cache::flush();
    $this->owner = User::factory()->create();
    $this->listing = RequestFixtures::listing(['number' => 10000001], $this->owner);
});

/** An answered request of the owner that took `$minutes` to answer, answered `$ago` minutes ago. */
function rtAnswered(object $test, int $minutes, int $ago = 0, ContactRequestStatus $status = ContactRequestStatus::Given): ContactRequest
{
    $answered = now()->subMinutes($ago);

    return ContactRequest::factory()->on($test->listing)->create(['status' => $status, 'created_at' => $answered->subMinutes($minutes), 'answered_at' => $answered]);
}

it('gives null for two answers and the median in minutes for five', function (): void {
    rtAnswered($this, 5);
    rtAnswered($this, 100);

    expect(app(ResponseTime::class)->forOwner($this->owner))->toBeNull();

    Cache::flush();
    foreach ([10, 20, 40] as $minutes) {
        rtAnswered($this, $minutes);
    }

    expect(app(ResponseTime::class)->forOwner($this->owner))->toBe(20);
});

it('gives the middle of the two in the middle for an even count, in whole minutes', function (): void {
    foreach ([10, 20, 31, 50] as $minutes) {
        rtAnswered($this, $minutes);
    }

    expect(app(ResponseTime::class)->forOwner($this->owner))->toBe(25);
});

it('answers with the one answer of three at the minimum, and counts a decline and a realtor mark as answers', function (): void {
    rtAnswered($this, 6, status: ContactRequestStatus::Declined);
    rtAnswered($this, 9, status: ContactRequestStatus::Agent);
    rtAnswered($this, 12);

    expect(app(ResponseTime::class)->forOwner($this->owner))->toBe(9);
});

it('leaves unanswered, expired and cancelled requests out', function (): void {
    foreach ([10, 20, 30] as $minutes) {
        rtAnswered($this, $minutes);
    }
    ContactRequest::factory()->on($this->listing)->count(3)->create(['created_at' => now()->subDays(2)]);
    ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Expired)->create(['created_at' => now()->subDays(3)]);
    ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Cancelled)->create(['created_at' => now()->subDays(3)]);

    expect(app(ResponseTime::class)->forOwner($this->owner))->toBe(20);
});

it('takes the owner\'s last 20 answers only', function (): void {
    foreach (range(1, 5) as $index) {
        rtAnswered($this, 1000, ago: 500 + $index);
    }
    foreach (range(1, 20) as $index) {
        rtAnswered($this, $index, ago: $index);
    }

    expect(app(ResponseTime::class)->forOwner($this->owner))->toBe(10);
});

it('counts the owner\'s own listings only', function (): void {
    foreach ([10, 20, 30] as $minutes) {
        rtAnswered($this, $minutes);
    }
    $other = RequestFixtures::listing(['number' => 10000002]);
    foreach ([500, 600, 700] as $minutes) {
        ContactRequest::factory()->on($other)->create(['status' => ContactRequestStatus::Given, 'created_at' => now()->subMinutes($minutes), 'answered_at' => now()]);
    }

    expect(app(ResponseTime::class)->forOwner($this->owner))->toBe(20)
        ->and(app(ResponseTime::class)->forOwner(User::query()->findOrFail($other->user_id)))->toBe(600);
});

it('caches the answer per owner for ten minutes', function (): void {
    $time = app(ResponseTime::class);
    expect($time->forOwner($this->owner))->toBeNull()
        ->and(Cache::has(ResponseTime::key($this->owner->id)))->toBeTrue();

    foreach ([10, 20, 30] as $minutes) {
        rtAnswered($this, $minutes);
    }
    $this->travel(9)->minutes();
    expect($time->forOwner($this->owner))->toBeNull();

    $this->travel(2)->minutes();
    expect($time->forOwner($this->owner))->toBe(20);
});
