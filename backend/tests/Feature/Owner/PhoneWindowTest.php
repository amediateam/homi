<?php

use App\Enums\OwnerListingStatus;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\OwnerListing;
use App\Models\OwnerPhoneDenial;
use App\Models\User;
use App\Services\Listings\AuthorKey;
use App\Services\Owner\OwnerPhone;
use App\Services\Owner\PhoneWindow;
use Laravel\Sanctum\Sanctum;

/*
 * WP-84 part B, "The phone window and the number": the window of `phone-request`, the contact the bot hands to
 * `PhoneWindow::accept()` (WP-88's seam), and the `denied` and `limit` checks at the confirmation.
 */

const OWNER_TG = 700100200;

beforeEach(function (): void {
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    $this->user = User::factory()->create(['telegram_user_id' => OWNER_TG]);
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
    $this->draft = OwnerListing::factory()->for($this->user)->filled()->create(['phone_error' => 'not_uz']);
});

function shareContact(int $contactUserId, string $raw, int $sender = OWNER_TG): ?OwnerListing
{
    return app(PhoneWindow::class)->accept($sender, $contactUserId, OwnerPhone::fromContact($raw) ?? throw new LogicException('Not a number.'));
}

it('opens the window for ten minutes, clears the error, and a second call extends it', function (): void {
    $this->travelTo(now()->startOfMinute());
    $this->postJson("/api/v1/owner/listings/{$this->draft->id}/phone-request")->assertOk()
        ->assertJsonPath('meta.source', 'native')->assertJsonPath('data.phone_error', null);
    expect($this->draft->fresh()?->phone_window_until?->equalTo(now()->addMinutes(10)))->toBeTrue();

    $this->travel(5)->minutes();
    $this->postJson("/api/v1/owner/listings/{$this->draft->id}/phone-request")->assertOk();
    expect($this->draft->fresh()?->phone_window_until?->equalTo(now()->addMinutes(10)))->toBeTrue();
});

it('takes the owner\'s own Uzbek number inside the window and shows it to the owner only', function (): void {
    $this->postJson("/api/v1/owner/listings/{$this->draft->id}/phone-request")->assertOk();

    $listing = shareContact(OWNER_TG, '998 90 123 45 67');
    $stored = $this->draft->fresh();

    expect($listing?->id)->toBe($this->draft->id)
        ->and($stored?->phone?->reveal())->toBe('+998901234567')
        ->and($stored?->phone_author_key)->toBe(AuthorKey::forPhone('+998901234567')?->key)
        ->and($stored?->phone_window_until)->toBeNull()
        ->and($stored?->phone_consented_at)->not->toBeNull()
        ->and($stored?->phone_consent_version)->toBe(config('owner.consent_version'))
        ->and($stored?->toArray())->not->toHaveKey('phone');

    $this->getJson("/api/v1/owner/listings/{$this->draft->id}")->assertOk()
        ->assertJsonPath('data.phone_set', true)->assertJsonPath('data.phone_display', '+998 90 123-45-67')
        ->assertJsonPath('data.phone_error', null);
    expect($this->getJson('/api/v1/owner/listings')->getContent())->not->toContain('901234567')->not->toContain('123-45-67');
});

it('gives the number to the newest listing by creation when two windows are open', function (): void {
    $newest = $this->draft;
    $older = OwnerListing::factory()->for($this->user)->filled()->create(['created_at' => now()->subHour()]);
    expect(strcmp($older->id, $newest->id))->toBeGreaterThan(0);
    $older->forceFill(['phone_window_until' => now()->addMinutes(10)])->save();
    $newest->forceFill(['phone_window_until' => now()->addMinutes(5)])->save();

    expect(shareContact(OWNER_TG, '+998901234567')?->id)->toBe($newest->id)
        ->and($newest->fresh()?->phone?->reveal())->toBe('+998901234567')
        ->and($older->fresh()?->phone)->toBeNull()
        ->and($older->fresh()?->phone_window_until)->not->toBeNull();
});

it('closes the owner\'s other windows when one opens, so the contact goes to the listing asked last', function (): void {
    $older = OwnerListing::factory()->for($this->user)->filled()->create(['created_at' => now()->subHour()]);
    $this->postJson("/api/v1/owner/listings/{$this->draft->id}/phone-request")->assertOk();
    $this->postJson("/api/v1/owner/listings/{$older->id}/phone-request")->assertOk();

    expect($this->draft->fresh()?->phone_window_until)->toBeNull()
        ->and(shareContact(OWNER_TG, '+998901234567')?->id)->toBe($older->id)
        ->and($this->draft->fresh()?->phone)->toBeNull();
});

it('refuses a forwarded contact and a foreign number, and ignores a contact outside the window', function (): void {
    $this->postJson("/api/v1/owner/listings/{$this->draft->id}/phone-request")->assertOk();

    shareContact(555, '+998901234567');
    expect($this->draft->fresh()?->phone_error?->value)->toBe('not_own')->and($this->draft->fresh()?->phone)->toBeNull();

    shareContact(OWNER_TG, '+7 916 123 45 67');
    expect($this->draft->fresh()?->phone_error?->value)->toBe('not_uz')->and($this->draft->fresh()?->phone)->toBeNull();

    $this->travel(11)->minutes();
    expect(shareContact(OWNER_TG, '+998901234567'))->toBeNull()
        ->and($this->draft->fresh()?->phone)->toBeNull();
    expect(shareContact(OWNER_TG, '+998901234567', sender: 999))->toBeNull();
});

it('rejects a draft whose number is denied or already on the limit', function (): void {
    OwnerPhoneDenial::factory()->create(['phone_author_key' => AuthorKey::forPhone('+998901111111')?->key]);
    $this->postJson("/api/v1/owner/listings/{$this->draft->id}/phone-request")->assertOk();
    shareContact(OWNER_TG, '+998901111111');

    expect($this->draft->fresh()?->status)->toBe(OwnerListingStatus::Rejected)
        ->and($this->draft->fresh()?->reject_reason?->value)->toBe('denied')
        ->and(OwnerPhoneDenial::query()->sole()->last_hit_at)->not->toBeNull();

    $second = OwnerListing::factory()->for($this->user)->filled()->create();
    OwnerListing::factory()->for(User::factory())->active()->withPhone('+998902222222')->count(2)->create();
    $this->postJson("/api/v1/owner/listings/{$second->id}/phone-request")->assertOk();
    shareContact(OWNER_TG, '+998902222222');

    expect($second->fresh()?->status)->toBe(OwnerListingStatus::Rejected)->and($second->fresh()?->reject_reason?->value)->toBe('limit');
});

it('keeps the number of a published listing when a refused number is shared', function (): void {
    $active = OwnerListing::factory()->for($this->user)->active()->withPhone('+998903333333')->create();
    OwnerPhoneDenial::factory()->create(['phone_author_key' => AuthorKey::forPhone('+998904444444')?->key]);
    $this->postJson("/api/v1/owner/listings/{$active->id}/phone-request")->assertOk();

    shareContact(OWNER_TG, '+998904444444');

    expect($active->fresh()?->phone?->reveal())->toBe('+998903333333')
        ->and($active->fresh()?->status)->toBe(OwnerListingStatus::Active)
        ->and($active->fresh()?->phone_window_until)->toBeNull();
});

it('refuses to take a number without the author key secret', function (): void {
    config(['contacts.author_key_secret' => '']);
    $this->postJson("/api/v1/owner/listings/{$this->draft->id}/phone-request")->assertOk();

    expect(fn () => shareContact(OWNER_TG, '+998901234567'))->toThrow(SourceUnavailable::class)
        ->and($this->draft->fresh()?->phone)->toBeNull();
});

it('prints the number as [hidden] in every form', function (): void {
    $phone = OwnerPhone::fromContact('+998901234567');

    expect((string) $phone)->toBe('[hidden]')
        ->and(json_encode(['phone' => $phone]))->toBe('{"phone":"[hidden]"}')
        ->and(print_r($phone, true))->not->toContain('901234567')
        ->and(var_export($phone, true))->not->toContain('901234567')
        ->and(serialize($phone))->not->toContain('901234567');
});
