<?php

use App\Enums\ContactMode;
use App\Enums\ContactRequestStatus;
use App\Enums\ListingOrigin;
use App\Enums\SourceDriver;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Listings\ListingOverlay;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Sources\SourceContext;
use App\Telegram\Keyboards\ListingCardKeyboard;
use App\Telegram\Rendering\CardVariant;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Rendering\ListingCardRenderer;
use Tests\Support\Bot\CardFixtures;

function nativeKeyboardCard(array $changes = []): ListingCardData
{
    return CardFixtures::data([
        'origin' => ListingOrigin::Native,
        'sourceChannel' => null,
        'sourcePostId' => null,
        'ownerVerified' => true,
        'contactMode' => ContactMode::Request,
        'hasPhone' => false,
        ...$changes,
    ]);
}

it('uses the final row for an eligible native request or a disclosed phone', function (?ContactMode $mode, ?ContactRequestStatus $status): void {
    $phone = $mode === ContactMode::Phone || ($mode === ContactMode::Request && $status === ContactRequestStatus::Given);
    $eligible = $mode === ContactMode::Request && in_array($status, [null, ContactRequestStatus::Expired], true);
    $card = nativeKeyboardCard(['contactMode' => $mode, 'requestStatus' => $status, 'hasPhone' => $phone]);
    $rows = ListingCardKeyboard::card($card, CardVariant::Default, photos: true)?->toArray()['inline_keyboard'];
    $buttons = array_merge(...$rows);
    $expected = ['text' => '✉️ Связаться с хозяином', 'url' => 'https://t.me/homi_test_bot?startapp=c_100001'];

    expect(in_array($expected, $buttons, true))->toBe($eligible)
        ->and(in_array('📞 Показать номер', array_column($buttons, 'text'), true))->toBe($phone);
    if ($eligible) {
        expect(end($rows))->toBe([$expected]);
    }
})->with([null, ...ContactMode::cases()], [null, ...ContactRequestStatus::cases()]);

it('omits the request row on rented, withdrawn and legacy cards and without a startapp address', function (): void {
    $card = nativeKeyboardCard();
    $labels = static function (ListingCardData $card, CardVariant $variant): array {
        $rows = ListingCardKeyboard::card($card, $variant, photos: false)?->toArray()['inline_keyboard'] ?? [];

        return array_column(array_merge(...$rows), 'text');
    };
    $key = '✉️ Связаться с хозяином';

    expect($labels($card, CardVariant::Rented))->not->toContain($key)
        ->and($labels($card->with(['withdrawn' => true]), CardVariant::Default))->not->toContain($key)
        ->and($labels($card->with(['withdrawn' => true]), CardVariant::Withdrawn))->toBe([])
        ->and($labels($card->with(['origin' => ListingOrigin::Legacy]), CardVariant::Default))->not->toContain($key)
        ->and($labels($card->with(['hasPhone' => true]), CardVariant::Default))->not->toContain($key);

    config(['brand.bot_username' => '']);
    expect($labels($card, CardVariant::Default))->not->toContain($key);
});

it('quotes the masked description from the native presenter', function (): void {
    config(['owner.public' => true]);
    $listing = OwnerListing::factory()->active()->create(['description' => 'Светлая квартира. +998 90 000 00 67']);
    $details = app(NativeListingSource::class)->details($listing->number, new SourceContext('ru', 'USD'));
    $card = ListingCardData::fromDetails($details, SourceDriver::Native, false, false, 'ru', 'USD');
    $rendered = app(ListingCardRenderer::class)->renderAs($card, false);

    expect($card->summary)->toBeNull()
        ->and($card->origin)->toBe(ListingOrigin::Native)
        ->and($card->contactMode)->toBe(ContactMode::Request)
        ->and($rendered->html)->toContain('<blockquote expandable>Светлая квартира. '.CardFixtures::MASKED.'</blockquote>')
        ->not->toContain(CardFixtures::RAW_DIGITS, '+998 90 000 00 67');
});

it('reads the seeker status from the native overlay', function (): void {
    config(['owner.public' => true]);
    $listing = OwnerListing::factory()->active()->create();
    $seeker = User::factory()->create();
    ContactRequest::factory()->on($listing)->for($seeker, 'seeker')->status(ContactRequestStatus::Agent)->create();
    $context = new SourceContext('ru', 'USD', $seeker);
    $details = app(NativeListingSource::class)->details($listing->number, $context);
    $overlaid = app(ListingOverlay::class)->card($details, $context);

    expect(ListingCardData::fromDetails($overlaid, SourceDriver::Native, false, false, 'ru', 'USD')->requestStatus)
        ->toBe(ContactRequestStatus::Declined);
});
