<?php

use App\Enums\CardStyle;
use App\Enums\Delivery\CardMessageState;
use App\Events\Listings\ListingWithdrawn;
use App\Models\BotListingMessage;
use App\Models\ListingMark;
use App\Models\User;
use Tests\Support\Bot\RichCards;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-66: a withdrawn or taken-down listing in the cards that are in chats already. The edit follows the kind the log
 * holds (`is_rich`), whatever style the user has now.
 */

const RICH_NOTICE = '🚫 Объявление снято';

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
    $this->user = User::factory()->telegram()->create();
});

/** @param  array<string, mixed>  $attributes */
function richSentCopy(User $user, array $attributes = []): BotListingMessage
{
    return BotListingMessage::factory()->rich()->for($user)->create(['listing_number' => 100001, ...$attributes]);
}

function richTakeDown(): void
{
    ListingMark::factory()->create(['listing_number' => 100001, 'taken_down_at' => now()]);
    ListingWithdrawn::dispatch(100001, 'takedown');
}

it('leaves the title and the notice of a rich copy its source withdrew', function (CardStyle $style, bool $on): void {
    RichCards::choose($this->user, $style, $on);
    $copy = richSentCopy($this->user);

    ListingWithdrawn::dispatch(100001, 'source');

    $edit = $this->api->calls()[0][1];
    expect($this->api->methods())->toBe(['editMessageText'])
        ->and($edit)->not->toHaveKey('text')
        ->and($edit['message_id'])->toBe($copy->message_id)
        ->and(RichCards::texts($edit['rich_message']))->toBe(['2-комн. квартира · аренда', RICH_NOTICE])
        ->and(RichCards::media($edit['rich_message']))->toBe([])
        ->and($edit['reply_markup'])->toBe(['inline_keyboard' => []])
        ->and($copy->refresh()->state)->toBe(CardMessageState::EditedWithdrawn);
    $this->api->assertNoViolations();
})->with([
    'rich as before' => [CardStyle::Rich, true],
    'classic chosen since' => [CardStyle::Classic, true],
    'the switch off since' => [CardStyle::Rich, false],
]);

it('leaves the notice alone of a rich copy whose listing HOMI took down, whatever happened to it before', function (CardMessageState $state, CardStyle $style, bool $on): void {
    RichCards::choose($this->user, $style, $on);
    $copy = richSentCopy($this->user, ['state' => $state]);

    richTakeDown();

    $edit = $this->api->calls()[0][1];
    expect($this->api->methods())->toBe(['editMessageText'])
        ->and(RichCards::texts($edit['rich_message']))->toBe([RICH_NOTICE])
        ->and(RichCards::media($edit['rich_message']))->toBe([])
        ->and($edit['reply_markup'])->toBe(['inline_keyboard' => []])
        ->and($copy->refresh()->state)->toBe(CardMessageState::EditedTakedown);
    $this->api->assertNoViolations();
})->with([
    'sent' => [CardMessageState::Sent, CardStyle::Rich, true],
    'edited for its source' => [CardMessageState::EditedWithdrawn, CardStyle::Rich, true],
    'an edit failed' => [CardMessageState::EditFailed, CardStyle::Rich, true],
    'classic chosen since' => [CardMessageState::Sent, CardStyle::Classic, true],
    'the switch off since' => [CardMessageState::Sent, CardStyle::Rich, false],
]);

it('edits a classic copy as a classic one although the user chose the rich card since', function (bool $photo, string $cause, string $method): void {
    RichCards::choose($this->user);
    BotListingMessage::factory()->for($this->user)->create(['listing_number' => 100001, 'is_photo' => $photo]);

    $cause === 'takedown' ? richTakeDown() : ListingWithdrawn::dispatch(100001, $cause);

    expect($this->api->methods())->toBe([$method])
        ->and($this->api->calls()[0][1])->not->toHaveKey('rich_message');
})->with([
    'a photo, the source' => [true, 'source', 'editMessageCaption'],
    'a photo, a takedown' => [true, 'takedown', 'editMessageMedia'],
    'a text, the source' => [false, 'source', 'editMessageText'],
    'a text, a takedown' => [false, 'takedown', 'editMessageText'],
]);

it('takes a listing down as plain text when Telegram refuses the rich notice', function (bool $accepted, CardMessageState $state): void {
    $copy = richSentCopy($this->user);
    $this->api->answer('editMessageText', RichCards::refused(), ...($accepted ? [] : [RichCards::refused()]));

    richTakeDown();

    $second = $this->api->calls()[1][1];
    expect($this->api->methods())->toBe(['editMessageText', 'editMessageText'])
        ->and($second)->not->toHaveKey('rich_message')
        ->and($second['text'])->toBe(RICH_NOTICE)
        ->and($second['reply_markup'])->toBe(['inline_keyboard' => []])
        ->and($copy->refresh()->state)->toBe($state);
})->with([
    'accepted' => [true, CardMessageState::EditedTakedown],
    'refused too' => [false, CardMessageState::EditFailed],
]);

it('makes one call when a second one cannot help', function (string $cause, array $answer, CardMessageState $state): void {
    $copy = richSentCopy($this->user);
    $this->api->answer('editMessageText', $answer);

    $cause === 'takedown' ? richTakeDown() : ListingWithdrawn::dispatch(100001, $cause);

    expect($this->api->methods())->toBe(['editMessageText'])
        ->and($copy->refresh()->state)->toBe($state);
})->with([
    'a refused source edit' => ['source', RichCards::refused(), CardMessageState::EditFailed],
    'a takedown of a deleted message' => ['takedown', FakeBotApi::error(400, 'Bad Request: message to edit not found'), CardMessageState::EditFailed],
    'a takedown of an old message' => ['takedown', FakeBotApi::error(400, "Bad Request: message can't be edited"), CardMessageState::EditFailed],
    'a takedown already shown' => ['takedown', FakeBotApi::notModified(), CardMessageState::EditedTakedown],
]);
