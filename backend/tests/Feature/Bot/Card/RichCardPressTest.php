<?php

use App\Enums\CardStyle;
use App\Models\BotListingMessage;
use App\Models\ListingVote;
use App\Services\Delivery\CardPhotoSource;
use App\Services\Identity\UserResolver;
use App\Telegram\Rendering\BotText;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RichCards;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-66: a press on a card that is in the chat already. What the press redraws follows the pressed copy, not the user's
 * style of today: a rich copy stays rich, a classic copy stays classic. Each press goes through the webhook with the
 * message the chat shows (`RichCards::shown()`).
 */

const RICH_FILE_IDS = ['photo-1001-1', 'photo-1001-2'];

beforeEach(function (): void {
    config(['telegram.media.upload' => false, 'brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/']);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
    $this->source = RichCards::listing(2);
    RichCards::choose($this->user);
    RichCards::send($this->user);
    $this->copy = RichCards::shown($this->api);
});

/** @return list<string> the Bot API methods after the first `$skip` calls (the card itself is the first) */
function richPressMethods(FakeBotApi $api, int $skip = 1): array
{
    return array_slice($api->methods(), $skip);
}

/**
 * The parameters of the last call of the method.
 *
 * @return array<string, mixed>
 */
function richPressLast(FakeBotApi $api, string $method): array
{
    $calls = array_filter($api->calls(), static fn (array $call): bool => $call[0] === $method);

    return $calls === [] ? test()->fail("{$method} was not called.") : end($calls)[1];
}

/**
 * The callback data of the buttons, without the listing.
 *
 * @param  array<string, mixed>  $params
 * @return list<string>
 */
function richPressButtons(array $params): array
{
    $data = array_filter(array_column(array_merge(...$params['reply_markup']['inline_keyboard']), 'callback_data'));

    return array_values(array_map(static fn (string $value): string => explode(':', $value, 4)[3], $data));
}

/**
 * The copy as it was sent, and as it is after «Уже сдано».
 *
 * @param  array<string, mixed>  $copy
 * @return array<string, mixed>
 */
function richPressRented(FakeBotApi $api, UpdateFactory $factory, array $copy): array
{
    RichCards::press($factory, $copy, 100012, 'rt', '1');

    return RichCards::shown($api);
}

dataset('styles since the send', [
    'rich as before' => [CardStyle::Rich, true],
    'classic chosen since' => [CardStyle::Classic, true],
    'the switch off since' => [CardStyle::Rich, false],
]);

it('changes ⭐ on the keyboard alone, there and back', function (CardStyle $style, bool $on): void {
    RichCards::choose($this->user, $style, $on);

    RichCards::press($this->factory, $this->copy, 100012, 'fv', '1');
    $added = richPressLast($this->api, 'editMessageReplyMarkup');
    RichCards::press($this->factory, RichCards::shown($this->api), 100012, 'fv', '0');

    expect(richPressMethods($this->api))->toBe(['editMessageReplyMarkup', 'answerCallbackQuery', 'editMessageReplyMarkup', 'answerCallbackQuery'])
        ->and($added['message_id'])->toBe($this->copy['message_id'])
        ->and(richPressButtons($added))->toBe(['map', 'fv:0', 'ag:1', 'rt:1', 'hs', 'ct'])
        ->and(richPressButtons(richPressLast($this->api, 'editMessageReplyMarkup')))->toBe(['map', 'fv:1', 'ag:1', 'rt:1', 'hs', 'ct'])
        ->and($this->user->favorites()->count())->toBe(0);
})->with('styles since the send');

it('redraws the whole card on «Уже сдано» and «Не сдано», with its photos', function (CardStyle $style, bool $on): void {
    RichCards::choose($this->user, $style, $on);

    $rented = richPressRented($this->api, $this->factory, $this->copy);
    $marked = richPressLast($this->api, 'editMessageText');
    RichCards::press($this->factory, $rented, 100012, 'rt', '0');
    $undone = richPressLast($this->api, 'editMessageText');

    expect(richPressMethods($this->api))->toBe(['editMessageText', 'answerCallbackQuery', 'editMessageText', 'answerCallbackQuery'])
        ->and($marked)->not->toHaveKey('text')
        ->and(RichCards::texts($marked['rich_message']))->toContain(BotText::plain('card.rented.line'))
        ->and(RichCards::media($marked['rich_message']))->toBe(RICH_FILE_IDS)
        ->and(richPressButtons($marked))->toBe(['map', 'fv:1', 'rt:0', 'ct'])
        ->and(RichCards::texts($undone['rich_message']))->not->toContain(BotText::plain('card.rented.line'))
        ->and(RichCards::media($undone['rich_message']))->toBe(RICH_FILE_IDS)
        ->and(richPressButtons($undone))->toContain('rt:1')
        ->and(ListingVote::query()->sole()->withdrawn_at)->not->toBeNull();
    $this->api->assertNoViolations();
})->with('styles since the send');

it('keeps a classic copy classic although the user chose the rich card since', function (int $photos, string $method, string $field): void {
    $this->source->details = RichCards::details($photos);
    RichCards::choose($this->user, CardStyle::Classic);
    RichCards::send($this->user);
    $copy = RichCards::shown($this->api);
    RichCards::choose($this->user);

    RichCards::press($this->factory, $copy, 100012, 'fv', '1');
    RichCards::press($this->factory, $copy, 100012, 'rt', '1');

    $edit = richPressLast($this->api, $method);
    expect(richPressMethods($this->api, 2))->toBe([$method, 'answerCallbackQuery', $method, 'answerCallbackQuery'])
        ->and($edit)->toHaveKey($field)->not->toHaveKey('rich_message')
        ->and($edit[$field])->toContain(BotText::get('card.rented.line'));
})->with([
    'a photo card' => [2, 'editMessageCaption', 'caption'],
    'a text card' => [0, 'editMessageText', 'text'],
]);

it('opens the hide submenu and returns the rich keyboard on ✖️ Отмена', function (): void {
    RichCards::press($this->factory, $this->copy, 100012, 'hs');
    $submenu = richPressButtons(richPressLast($this->api, 'editMessageReplyMarkup'));
    RichCards::press($this->factory, RichCards::shown($this->api), 100012, 'hx');

    expect(richPressMethods($this->api))->toBe(['answerCallbackQuery', 'editMessageReplyMarkup', 'answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($submenu)->toContain('hx')
        ->and(richPressLast($this->api, 'editMessageReplyMarkup')['reply_markup'])->toBe($this->copy['reply_markup']);
});

it('answers «Это риелтор» with a toast and leaves the card alone', function (): void {
    RichCards::press($this->factory, $this->copy, 100012, 'ag', '1');

    expect(richPressMethods($this->api))->toBe(['answerCallbackQuery'])
        ->and(ListingVote::query()->count())->toBe(1);
});

it('sends the point of the listing, and takes the map button off a card whose listing lost it', function (): void {
    RichCards::press($this->factory, $this->copy, 100012, 'map');
    expect(richPressMethods($this->api))->toBe(['answerCallbackQuery', 'sendVenue']);

    $this->source->details = RichCards::details(2, ['location' => null]);
    RichCards::press($this->factory, $this->copy, 100012, 'map');

    expect(richPressMethods($this->api, 3))->toBe(['editMessageReplyMarkup', 'answerCallbackQuery'])
        ->and(richPressButtons(richPressLast($this->api, 'editMessageReplyMarkup')))->toBe(['fv:1', 'ag:1', 'rt:1', 'hs', 'ct']);
});

it('redraws a card whose listing was withdrawn as the notice, without photos and buttons', function (array $press): void {
    $this->source->details = RichCards::details(2, ['status_text' => 'Объявление снято']);

    RichCards::press($this->factory, $this->copy, 100012, ...$press);

    $edit = richPressLast($this->api, 'editMessageText');
    expect(richPressMethods($this->api))->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(RichCards::texts($edit['rich_message']))->toContain(BotText::plain('card.withdrawn'))
        ->and(RichCards::media($edit['rich_message']))->toBe([])
        ->and($edit['reply_markup'])->toBe(['inline_keyboard' => []]);
})->with(['a favourite' => [['fv', '1']], 'the map' => [['map']]]);

it('knows a rich copy by the log when Telegram no longer gives the message, and redraws it whole', function (bool $logged): void {
    if (! $logged) {
        BotListingMessage::query()->delete();
    }

    $copy = ['message_id' => $this->copy['message_id'], 'chat' => $this->copy['chat'], 'date' => 0];
    $update = $this->factory->callback('noop:1', $copy['message_id']);
    $update['callback_query']['data'] = $this->copy['reply_markup']['inline_keyboard'][1][1]['callback_data'];
    $update['callback_query']['message'] = $copy;
    $this->factory->post($update)->assertOk();

    $edit = richPressLast($this->api, 'editMessageText');
    expect(richPressMethods($this->api))->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(isset($edit['rich_message']))->toBe($logged)
        ->and(isset($edit['text']))->toBe(! $logged)
        ->and(richPressButtons($edit))->toContain('fv:0');
})->with(['logged as rich' => [true], 'not in the log' => [false]]);

it('redraws the whole card on ⭐ while the copy says rented and the mark is gone', function (Closure $stale): void {
    $rented = richPressRented($this->api, $this->factory, $this->copy);
    ListingVote::query()->update(['withdrawn_at' => now()]);
    $skip = count($this->api->calls());

    RichCards::press($this->factory, $stale($rented, $this->copy), 100012, 'fv', '1');

    $edit = richPressLast($this->api, 'editMessageText');
    expect(richPressMethods($this->api, $skip))->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(RichCards::texts($edit['rich_message']))->not->toContain(BotText::plain('card.rented.line'))
        ->and(richPressButtons($edit))->toContain('rt:1')->toContain('fv:0');
})->with([
    'the buttons and the body say so' => [fn (array $rented): array => $rented],
    'only the buttons' => [fn (array $rented, array $sent): array => [...$rented, 'rich_message' => $sent['rich_message']]],
    'only the body' => [fn (array $rented, array $sent): array => [...$rented, 'reply_markup' => $sent['reply_markup']]],
    'the buttons are not given' => [fn (array $rented): array => array_diff_key($rented, ['reply_markup' => true])],
]);

it('puts the new button under the old card when Telegram refuses the redraw, and takes the addresses next time', function (string $value): void {
    $copy = $value === '1' ? $this->copy : richPressRented($this->api, $this->factory, $this->copy);
    $skip = count($this->api->calls());
    $this->api->answer('editMessageText', RichCards::refused());

    RichCards::press($this->factory, $copy, 100012, 'rt', $value);

    $keyboard = richPressLast($this->api, 'editMessageReplyMarkup');
    expect(richPressMethods($this->api, $skip))->toBe(['editMessageText', 'editMessageReplyMarkup', 'answerCallbackQuery'])
        ->and($keyboard['message_id'])->toBe($copy['message_id'])
        ->and(richPressButtons($keyboard))->toContain($value === '1' ? 'rt:0' : 'rt:1');

    RichCards::press($this->factory, RichCards::shown($this->api), 100012, 'rt', $value === '1' ? '0' : '1');

    expect(RichCards::media(richPressLast($this->api, 'editMessageText')['rich_message']))->toBe(RichCards::photos(2));
})->with(['«Уже сдано»' => ['1'], '«Не сдано»' => ['0']]);

it('makes no second call when the refusal says the message itself cannot change', function (array $answer): void {
    $this->api->answer('editMessageText', $answer);

    RichCards::press($this->factory, $this->copy, 100012, 'rt', '1');

    expect(richPressMethods($this->api))->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(richPressLast($this->api, 'answerCallbackQuery')['text'])->toBe(BotText::plain('card.rented.marked'))
        ->and(app(CardPhotoSource::class)->cached(RichCards::photos(2)[0]))->toBe(RICH_FILE_IDS[0]);
})->with([
    'not modified' => [FakeBotApi::notModified()],
    'not found' => [FakeBotApi::error(400, 'Bad Request: message to edit not found')],
    'too old' => [FakeBotApi::error(400, "Bad Request: message can't be edited")],
]);

it('keeps the photos of the copy although the listing is flagged as without photos', function (): void {
    CardPhotoSource::markPhotosGone(100012);

    RichCards::press($this->factory, $this->copy, 100012, 'rt', '1');

    expect(RichCards::media(richPressLast($this->api, 'editMessageText')['rich_message']))->toBe(RICH_FILE_IDS);
});

it('changes the keyboard alone when a redraw would take the photos away', function (): void {
    config(['telegram.media.upload' => true]);
    CardFixtures::media(['/stub/']);
    array_map(app(CardPhotoSource::class)->forget(...), RichCards::photos(2));

    RichCards::press($this->factory, $this->copy, 100012, 'rt', '1');

    expect(richPressMethods($this->api))->toBe(['editMessageReplyMarkup', 'answerCallbackQuery'])
        ->and(richPressButtons(richPressLast($this->api, 'editMessageReplyMarkup')))->toContain('rt:0');
});

it('redraws a copy without photos whole', function (): void {
    $bare = $this->copy;
    $bare['rich_message']['blocks'] = array_values(array_filter($bare['rich_message']['blocks'], static fn (array $block): bool => $block['type'] !== 'slideshow'));
    CardPhotoSource::markPhotosGone(100012);

    RichCards::press($this->factory, $bare, 100012, 'rt', '1');

    $edit = richPressLast($this->api, 'editMessageText');
    expect(richPressMethods($this->api))->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(RichCards::texts($edit['rich_message']))->toContain(BotText::plain('card.rented.line'))
        ->and(RichCards::media($edit['rich_message']))->toBe([]);
});

it('redraws a rich copy as rich while new cards of the listing go classic, and a refused redraw starts no such hour', function (): void {
    $this->api->answer('editMessageText', RichCards::refused());
    RichCards::press($this->factory, $this->copy, 100012, 'rt', '1');
    RichCards::send($this->user);
    expect(array_count_values($this->api->methods())['sendRichMessage'])->toBe(2);

    $this->api->answer('sendRichMessage', RichCards::refused());
    RichCards::send($this->user);
    RichCards::press($this->factory, $this->copy, 100012, 'rt', '0');

    expect(array_slice($this->api->methods(), -2))->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(richPressLast($this->api, 'editMessageText'))->toHaveKey('rich_message');
});
