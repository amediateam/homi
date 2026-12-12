<?php

use App\Enums\Owner\OwnerOutcome;
use App\Models\OwnerVerification;
use App\Models\User;
use App\Services\Owner\OwnerVerificationService;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Rendering\BotText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 * WP-56, "Tests" row 2: `verify()` stores the keyed hash and the date and answers `VerifiedNoListings` (Wave 1,
 * Q-API-062); the same number again refreshes the date; another number replaces the hash; `remove()` deletes the row.
 * The three outcomes not reachable in Wave 1 are keyed to their catalogue texts.
 */

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['telegram.phone_hmac_pepper' => str_repeat('p', 32)]);
    $this->service = new OwnerVerificationService;
    $this->user = User::factory()->create();
});

it('stores the hash and the date, and answers verified without listings', function (): void {
    $this->freezeSecond();
    $hash = PhoneHmac::of('+998000000001');

    expect($this->service->verify($this->user, $hash))->toBe(OwnerOutcome::VerifiedNoListings);

    $row = OwnerVerification::query()->sole();
    expect($row->user_id)->toBe($this->user->id)
        ->and($row->phone_hmac)->toBe($hash)
        ->and($row->verified_at->equalTo(now()))->toBeTrue()
        ->and($this->service->statusOf($this->user)?->is($row))->toBeTrue();
});

it('refreshes the date when the same number is verified again', function (): void {
    $this->freezeSecond();
    $hash = PhoneHmac::of('+998000000001');
    $this->service->verify($this->user, $hash);
    $this->travel(3)->days();

    $this->service->verify($this->user, $hash);

    $row = OwnerVerification::query()->sole();
    expect($row->phone_hmac)->toBe($hash)
        ->and($row->verified_at->equalTo(now()))->toBeTrue();
});

it('replaces the hash when another number is verified', function (): void {
    $this->service->verify($this->user, PhoneHmac::of('+998000000001'));

    $this->service->verify($this->user, PhoneHmac::of('+998000000002'));

    expect(OwnerVerification::query()->sole()->phone_hmac)->toBe(PhoneHmac::of('+998000000002'));
});

it('keeps one row per user and leaves other users\' rows alone', function (): void {
    $other = OwnerVerification::factory()->create();

    $this->service->verify($this->user, PhoneHmac::of('+998000000001'));
    $this->service->remove($this->user);

    expect(OwnerVerification::query()->sole()->is($other))->toBeTrue()
        ->and($this->service->statusOf($this->user))->toBeNull();
});

it('removes the row, and a removal without a row is no error', function (): void {
    $this->service->verify($this->user, PhoneHmac::of('+998000000001'));

    $this->service->remove($this->user);
    $this->service->remove($this->user);

    expect(OwnerVerification::query()->count())->toBe(0);
});

it('refuses anything that is not a keyed hash, a raw number above all', function (string $value): void {
    expect(fn () => $this->service->verify($this->user, $value))->toThrow(InvalidArgumentException::class);
    expect(OwnerVerification::query()->count())->toBe(0);
})->with(['+998000000001', '998000000001', '', 'ABCDEF'.str_repeat('0', 58), str_repeat('a', 63), str_repeat('a', 65)]);

it('keys every outcome to a text of the catalogue', function (OwnerOutcome $outcome, string $key, bool $verified): void {
    expect($outcome->textKey())->toBe($key)
        ->and($outcome->isVerified())->toBe($verified);

    foreach (['ru', 'uz', 'en'] as $locale) {
        expect(BotText::has($key, $locale))->toBeTrue("{$locale} {$key}");
    }
})->with([
    [OwnerOutcome::VerifiedNoListings, 'owner.no_listings', true],
    [OwnerOutcome::VerifiedWithListings, 'owner.verified_with_listings', true],
    [OwnerOutcome::RefusedManyFlats, 'owner.refused_many_flats', false],
    [OwnerOutcome::RefusedRealtor, 'owner.refused_realtor', false],
]);
