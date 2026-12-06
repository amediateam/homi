<?php

use App\Enums\Personal\HiddenReason;
use App\Enums\Personal\ReportReason;
use App\Models\HiddenListing;
use App\Models\ListingVote;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Responder;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 9, sections 5, 6 and 9: `⭐ В избранное` / `★ В избранном` set the state their label names
 * (`FavoriteService`), `Уже сдано` / `↩️ Не сдано` report and withdraw the `rented` vote (`VoteService`, the voter's
 * hidden row with it); only the pressed copy is re-rendered (`CardSender::rerender()`), from the server state.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/']);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
});

function pressCard(UpdateFactory $factory, int $number, string $op, string $value, int $messageId = 300): void
{
    $factory->post($factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36($number), $op, $value), $messageId))->assertOk();
}

/** @return array<string, mixed> the parameters of the last call of the method */
function lastCall(FakeBotApi $api, string $method): array
{
    $calls = array_values(array_filter($api->calls(), static fn (array $call): bool => $call[0] === $method));

    return $calls === [] ? [] : $calls[array_key_last($calls)][1];
}

function markupOf(array $params): string
{
    return (string) json_encode($params['reply_markup'] ?? null, JSON_UNESCAPED_UNICODE);
}

function isFavourite(User $user, int $number): bool
{
    return $user->favorites()->where('listing_number', $number)->exists();
}

it('adds a favourite, re-renders the pressed copy with ★ and answers the toast', function (): void {
    pressCard($this->factory, 100001, 'fv', '1');

    expect(isFavourite($this->user, 100001))->toBeTrue()
        ->and($this->api->methods())->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(lastCall($this->api, 'editMessageText')['message_id'])->toBe(300)
        ->and(markupOf(lastCall($this->api, 'editMessageText')))->toContain(':fv:0')->toContain(BotText::plain('card.buttons.fav_on'))
        ->and(lastCall($this->api, 'answerCallbackQuery')['text'])->toBe(BotText::plain('card.fav.added'));
});

it('removes a favourite, re-renders with ⭐ and answers the toast', function (): void {
    pressCard($this->factory, 100001, 'fv', '1');
    pressCard($this->factory, 100001, 'fv', '0');

    expect(isFavourite($this->user, 100001))->toBeFalse()
        ->and(markupOf(lastCall($this->api, 'editMessageText')))->toContain(':fv:1')
        ->and(lastCall($this->api, 'answerCallbackQuery')['text'])->toBe(BotText::plain('card.fav.removed'));
});

it('does what the label of a stale copy says, never the opposite, and edits only the pressed copy (LB-BOT-007)', function (): void {
    pressCard($this->factory, 100001, 'fv', '1', 300);
    pressCard($this->factory, 100001, 'fv', '1', 301);

    expect($this->user->favorites()->count())->toBe(1)
        ->and(lastCall($this->api, 'editMessageText')['message_id'])->toBe(301);

    pressCard($this->factory, 100001, 'fv', '0', 300);
    pressCard($this->factory, 100001, 'fv', '0', 301);

    expect(isFavourite($this->user, 100001))->toBeFalse()
        ->and(array_column(array_map(static fn (array $call): array => $call[1], array_values(array_filter($this->api->calls(), static fn (array $call): bool => $call[0] === 'editMessageText'))), 'message_id'))->toBe([300, 301, 300, 301]);
});

it('marks a listing rented: one vote, hidden for the voter, the rented variant on the pressed copy', function (): void {
    pressCard($this->factory, 100001, 'rt', '1');

    $edit = lastCall($this->api, 'editMessageText');

    expect(ListingVote::query()->where('reason', ReportReason::Rented->value)->count())->toBe(1)
        ->and(HiddenListing::query()->where('user_id', $this->user->id)->value('reason'))->toBe(HiddenReason::ReportRented)
        ->and($edit['text'])->toStartWith(BotText::get('card.demo_marker')."\n".BotText::get('card.rented.line')."\n")
        ->and(markupOf($edit))->toContain(':rt:0')->not->toContain(':hs')->not->toContain(':ag:1')
        ->and(lastCall($this->api, 'answerCallbackQuery')['text'])->toBe(BotText::plain('card.rented.marked'));
});

it('counts a second rented press, on another copy, as the same vote and answers the same toast', function (): void {
    pressCard($this->factory, 100001, 'rt', '1', 300);
    pressCard($this->factory, 100001, 'rt', '1', 301);

    expect(ListingVote::query()->count())->toBe(1)
        ->and(lastCall($this->api, 'answerCallbackQuery')['text'])->toBe(BotText::plain('card.rented.marked'));
});

it('withdraws the rented vote with ↩️ Не сдано, shows the listing again and restores the default variant', function (): void {
    pressCard($this->factory, 100001, 'rt', '1');
    pressCard($this->factory, 100001, 'rt', '0');

    $edit = lastCall($this->api, 'editMessageText');

    expect(ListingVote::query()->sole()->withdrawn_at)->not->toBeNull()
        ->and(HiddenListing::query()->count())->toBe(0)
        ->and($edit['text'])->not->toContain(BotText::get('card.rented.line'))
        ->and(markupOf($edit))->toContain(':rt:1')->toContain(':hs')
        ->and(lastCall($this->api, 'answerCallbackQuery')['text'])->toBe(BotText::plain('card.rented.undone'));
});

it('shows the listing again on ↩️ Не сдано whatever hid it, a manual hide too (section 6.3)', function (): void {
    HiddenListing::factory()->create(['user_id' => $this->user->id, 'listing_number' => 100001, 'reason' => HiddenReason::Manual]);
    pressCard($this->factory, 100001, 'rt', '1');
    pressCard($this->factory, 100001, 'rt', '0');

    expect(HiddenListing::query()->count())->toBe(0)
        ->and(lastCall($this->api, 'answerCallbackQuery')['text'])->toBe(BotText::plain('card.rented.undone'));
});

it('keeps the rented variant when a favourite is pressed on it', function (): void {
    pressCard($this->factory, 100001, 'rt', '1');
    pressCard($this->factory, 100001, 'fv', '1');

    $edit = lastCall($this->api, 'editMessageText');

    expect($edit['text'])->toStartWith(BotText::get('card.demo_marker')."\n".BotText::get('card.rented.line'))
        ->and(markupOf($edit))->toContain(':fv:0')->toContain(':rt:0');
});

it('saves a withdrawn listing as a favourite and re-renders the copy into the withdrawn variant', function (): void {
    pressCard($this->factory, 100015, 'fv', '1');

    expect(isFavourite($this->user, 100015))->toBeTrue()
        ->and(lastCall($this->api, 'editMessageText')['text'])->toContain(BotText::get('card.withdrawn'))
        ->and(lastCall($this->api, 'editMessageText'))->not->toHaveKey('reply_markup')
        ->and(lastCall($this->api, 'answerCallbackQuery')['text'])->toBe(BotText::plain('card.fav.added'));
});

it('neither votes nor hides on a withdrawn listing', function (): void {
    pressCard($this->factory, 100015, 'rt', '1');

    expect(ListingVote::query()->count())->toBe(0)
        ->and(array_keys(lastCall($this->api, 'answerCallbackQuery')))->toBe(['callback_query_id']);
});

it('treats a forged state as an outdated button', function (string $op, string $value): void {
    pressCard($this->factory, 100001, $op, $value);

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->user->favorites()->count())->toBe(0)
        ->and(ListingVote::query()->count())->toBe(0);
})->with([['fv', '2'], ['rt', 'x'], ['rt', '10']]);

/** Runs a card press as the router runs the ledger row `$row`. */
function runCardRow(User $user, int $number, string $op, string $value, int $row): void
{
    $data = CallbackCodec::encode('cd', CallbackCodec::toBase36($number), $op, $value);
    $payload = CallbackCodec::decode($data);
    assert($payload instanceof CallbackPayload);
    $ctx = new BotContext($user, 'ru', UpdateFactory::FIRST_USER_ID, 300, $row, 'q-'.$row, IncomingUpdate::fromArray((new UpdateFactory)->callback($data, 300), 'homi_test_bot'), app(TelegramBot::class), $row);
    app(Responder::class)->send($ctx, app(CardCallback::class)->handle($ctx, $payload));
}

it('writes once per ledger row: a retried old press never overwrites a later one', function (): void {
    runCardRow($this->user, 100001, 'fv', '1', 51);
    runCardRow($this->user, 100001, 'fv', '0', 52);
    runCardRow($this->user, 100001, 'fv', '1', 51);

    expect(isFavourite($this->user, 100001))->toBeFalse();

    runCardRow($this->user, 100001, 'rt', '1', 53);
    runCardRow($this->user, 100001, 'rt', '0', 54);
    runCardRow($this->user, 100001, 'rt', '1', 53);

    expect(ListingVote::query()->sole()->withdrawn_at)->not->toBeNull();
});

it('acts on the listing of the pressed copy when two copies of different listings are pressed', function (): void {
    pressCard($this->factory, 100001, 'fv', '1', 300);
    pressCard($this->factory, 100012, 'rt', '1', 301);

    $edits = array_values(array_filter($this->api->calls(), static fn (array $call): bool => $call[0] === 'editMessageText'));

    expect(isFavourite($this->user, 100001))->toBeTrue()
        ->and(isFavourite($this->user, 100012))->toBeFalse()
        ->and(ListingVote::query()->where('user_id', $this->user->id)->pluck('listing_number')->all())->toBe([100012])
        ->and(array_map(static fn (array $call): int => $call[1]['message_id'], $edits))->toBe([300, 301])
        ->and(markupOf($edits[0][1]))->toContain(CallbackCodec::toBase36(100001).':fv:0')
        ->and(markupOf($edits[1][1]))->toContain(CallbackCodec::toBase36(100012).':rt:0');
});

it('re-renders a photo copy through its caption', function (): void {
    $update = $this->factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'fv', '1'), 300);
    unset($update['callback_query']['message']['text']);
    $update['callback_query']['message']['photo'] = [['file_id' => 'photo-300', 'file_unique_id' => 'u300', 'width' => 800, 'height' => 600]];
    $update['callback_query']['message']['caption'] = 'card';
    $this->factory->post($update)->assertOk();

    expect($this->api->methods())->toBe(['editMessageCaption', 'answerCallbackQuery'])
        ->and(markupOf(lastCall($this->api, 'editMessageCaption')))->toContain(':fv:0')
        ->and(isFavourite($this->user, 100001))->toBeTrue();
});

it('still answers the toast when the copy already shows the state ("message is not modified")', function (): void {
    $this->api->answer('editMessageText', FakeBotApi::notModified());

    pressCard($this->factory, 100001, 'fv', '1');

    expect($this->api->methods())->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(lastCall($this->api, 'answerCallbackQuery')['text'])->toBe(BotText::plain('card.fav.added'))
        ->and(isFavourite($this->user, 100001))->toBeTrue();
});
