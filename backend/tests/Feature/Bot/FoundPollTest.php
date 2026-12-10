<?php

use App\Enums\Personal\FoundAnswerType;
use App\Enums\Personal\FoundTrigger;
use App\Models\FoundAnswer;
use App\Models\TelegramUpdate;
use App\Services\Radar\FoundAskPolicy;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Handlers\FoundPoll;
use App\Telegram\Updates\UpdateRouter;
use Illuminate\Support\Facades\Cache;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-55 step 4, feature test 5: the poll «Нашли жильё?» (BOT-069 … BOT-071, BR-BOT-067, BR-BOT-070, BR-BOT-071). Its
 * presses are answered silently; one answer per poll (the first press removes the buttons, a double tap stores one
 * row); the codes are WP-13's (`homi`, not legacy's `kvadro`); «Где нашли?» fills the place of the `elsewhere` row.
 * Whether to ask is the rule of WP-45 (`FoundAskPolicy`), read once per pause or delete.
 */

beforeEach(function (): void {
    RadarScreens::install();
});

const POLL_KEYBOARD = [
    ['bot.found.answers.here', 'bot.found.answers.elsewhere'],
    ['bot.found.answers.searching', 'bot.found.answers.stopped'],
];

const WHERE_KEYBOARD = [
    ['bot.found.where_options.telegram', 'bot.found.where_options.olx'],
    ['bot.found.where_options.site', 'bot.found.where_options.agent'],
    ['bot.found.where_options.friends', 'bot.found.where_options.street'],
    ['bot.found.where_options.other'],
];

/** A conversation whose last bot message is the poll after a pause of the user's radar. */
function pollAfterPause(string $user = 'A'): Conversation
{
    RadarScreens::radar(RadarScreens::user($user));
    $chat = conversation($user);
    $chat->send('/subs')->expectNew(RadarScreens::list(1));
    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectSilent()->expectEdit(RadarScreens::card());
    $chat->press('bot.subs.buttons.pause')->expectToast('bot.subs.paused')->expectEdit(RadarScreens::card('bot.subs.card.status_paused'))
        ->expectNew(['parts' => ['bot.found.question', 'bot.found.question_hint']], POLL_KEYBOARD);

    return $chat;
}

/** @return list<array{answer: string|null, where: string|null, trigger: string|null}> */
function pollAnswerRows(): array
{
    return FoundAnswer::query()->orderBy('id')->get()->map(fn (FoundAnswer $row): array => [
        'answer' => $row->answer?->value, 'where' => $row->where?->value, 'trigger' => $row->trigger?->value,
    ])->all();
}

it('asks after a pause, naming the product, with four buttons two per row', function (): void {
    $chat = pollAfterPause();
    $poll = collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'sendMessage');

    expect($poll[1]['text'])->toContain('HOMI')
        ->and(array_map(fn (array $row): array => array_column($row, 'callback_data'), $poll[1]['reply_markup']['inline_keyboard']))
        ->toBe([['k1:fp:p:hm', 'k1:fp:p:el'], ['k1:fp:p:se', 'k1:fp:p:st']]);
});

it('stores each one-step answer with its trigger and ends without buttons', function (string $label, string $code, string $reply): void {
    $chat = pollAfterPause();

    $chat->press($label)->expectSilent()->expectEdit($reply, []);

    expect(pollAnswerRows())->toBe([['answer' => $code, 'where' => null, 'trigger' => 'pause']]);
})->with([
    'through HOMI' => ['bot.found.answers.here', 'homi', 'TXT-BOT-070'],
    'still looking' => ['bot.found.answers.searching', 'searching', 'bot.found.searching'],
    'not looking' => ['bot.found.answers.stopped', 'stopped', 'bot.found.stopped'],
]);

it('asks where after «Да, в другом месте» and stores the place on the same row', function (): void {
    $chat = pollAfterPause();

    $chat->press('bot.found.answers.elsewhere')->expectSilent()
        ->expectEdit(['parts' => ['bot.found.where', 'bot.found.where_hint']], WHERE_KEYBOARD);
    expect(pollAnswerRows())->toBe([['answer' => 'elsewhere', 'where' => null, 'trigger' => 'pause']]);

    $chat->press('bot.found.where_options.olx')->expectSilent()->expectEdit('TXT-BOT-070', []);

    expect(pollAnswerRows())->toBe([['answer' => 'elsewhere', 'where' => 'olx', 'trigger' => 'pause']]);
});

it('stores each place code', function (string $op, string $code): void {
    $chat = pollAfterPause();
    $chat->press('bot.found.answers.elsewhere')->expectSilent()->expectEdit(['parts' => ['bot.found.where', 'bot.found.where_hint']]);

    $chat->pressData(CallbackCodec::encode('fp', 'w', $op))->expectSilent()->expectEdit('TXT-BOT-070', []);

    expect(pollAnswerRows()[0]['where'])->toBe($code);
})->with([['tg', 'telegram'], ['ol', 'olx'], ['si', 'site'], ['ag', 'agent'], ['fr', 'friends'], ['st', 'street'], ['ot', 'other']]);

it('stores one row for a double tap, the second press answered silently', function (): void {
    $chat = pollAfterPause();

    $chat->press('bot.found.answers.here')->expectSilent()->expectEdit('TXT-BOT-070', []);
    $chat->pressData(CallbackCodec::encode('fp', 'p', 'hm'))->expectSilent();
    $chat->pressData(CallbackCodec::encode('fp', 'p', 'st'))->expectSilent();

    expect(pollAnswerRows())->toBe([['answer' => 'homi', 'where' => null, 'trigger' => 'pause']]);
});

it('stores one place for a double tap of a where option', function (): void {
    $chat = pollAfterPause();
    $chat->press('bot.found.answers.elsewhere')->expectSilent()->expectEdit(['parts' => ['bot.found.where', 'bot.found.where_hint']]);

    $chat->press('bot.found.where_options.other')->expectSilent()->expectEdit('TXT-BOT-070', []);
    $chat->pressData(CallbackCodec::encode('fp', 'w', 'ol'))->expectSilent();

    expect(pollAnswerRows())->toBe([['answer' => 'elsewhere', 'where' => 'other', 'trigger' => 'pause']]);
});

it('stores the delete trigger from a poll that followed a delete', function (): void {
    RadarScreens::radar(RadarScreens::user());
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));
    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectSilent()->expectEdit(RadarScreens::card());
    $chat->press('bot.subs.buttons.delete')->expectSilent()->expectEdit(['bot.subs.delete_confirm', ['title' => RadarScreens::TITLE]]);
    $chat->press('bot.subs.buttons.delete_yes')->expectToast('bot.subs.deleted')->expectEdit('TXT-BOT-057')
        ->expectNew(['parts' => ['bot.found.question', 'bot.found.question_hint']], POLL_KEYBOARD);

    expect(collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'sendMessage')[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toBe('k1:fp:d:hm');

    $chat->press('bot.found.answers.searching')->expectSilent()->expectEdit('bot.found.searching', []);

    expect(pollAnswerRows())->toBe([['answer' => 'searching', 'where' => null, 'trigger' => FoundTrigger::Delete->value]]);
});

it('sends no poll when the policy says not to ask: an answer of the last 30 days', function (): void {
    $user = RadarScreens::user();
    $user->foundAnswers()->create(['answer' => FoundAnswerType::Searching, 'trigger' => FoundTrigger::Pause]);
    RadarScreens::radar($user);
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));
    $chat->press(['bot.subs.row_active', ['title' => RadarScreens::TITLE]])->expectSilent()->expectEdit(RadarScreens::card());

    $chat->press('bot.subs.buttons.pause')->expectToast('bot.subs.paused')->expectEdit(RadarScreens::card('bot.subs.card.status_paused'))
        ->expectNothing();
});

it('does not ask twice in a day: the second pause of the day sends no poll', function (): void {
    $chat = pollAfterPause();
    $chat->pressOn(0, 'bot.subs.buttons.resume')->expectToast('TXT-BOT-063')->expectEdit(RadarScreens::card());

    $chat->pressOn(0, 'bot.subs.buttons.pause')->expectToast('bot.subs.paused')->expectEdit(RadarScreens::card('bot.subs.card.status_paused'))
        ->expectNothing();
});

it('takes a press as the presser\'s own answer: another user does not answer the poll of the first', function (): void {
    $chat = pollAfterPause();

    $chat->as('B')->pressData(CallbackCodec::encode('fp', 'p', 'hm'))->expectAlert('TXT-BOT-039')->expectKeyboardRemoved()->expectNothing();
    expect(FoundAnswer::query()->count())->toBe(0);

    $chat->as('A')->pressData(CallbackCodec::encode('fp', 'p', 'st'))->expectSilent()->expectEdit('bot.found.stopped', []);

    expect(FoundAnswer::query()->sole())->user_id->toBe(RadarScreens::user()->id)->answer->toBe(FoundAnswerType::Stopped);
});

it('answers a forged answer on a message that is no poll as outdated, removes its keyboard and stores nothing', function (string $data): void {
    RadarScreens::radar(RadarScreens::user());
    $chat = conversation();
    $chat->send('/subs')->expectNew(RadarScreens::list(1));

    $chat->pressData($data)->expectAlert('TXT-BOT-039')->expectKeyboardRemoved()->expectNothing();

    expect(FoundAnswer::query()->count())->toBe(0);
})->with(['pause trigger' => ['k1:fp:p:hm'], 'delete trigger' => ['k1:fp:d:st'], 'elsewhere' => ['k1:fp:p:el']]);

it('answers a press on an older poll, once the newer was answered, as outdated: the alert, its keyboard removed, no row', function (): void {
    $chat = pollAfterPause();
    Cache::forget(FoundAskPolicy::key(RadarScreens::user()));
    $chat->pressOn(0, 'bot.subs.buttons.resume');
    WizardHarness::skip($chat);
    $chat->pressOn(0, 'bot.subs.buttons.pause')->expectToast('bot.subs.paused')->expectEdit(RadarScreens::card('bot.subs.card.status_paused'))
        ->expectNew(['parts' => ['bot.found.question', 'bot.found.question_hint']], POLL_KEYBOARD);

    $chat->pressOn(2, 'bot.found.answers.searching')->expectSilent()->expectEdit('bot.found.searching', []);
    expect(FoundAnswer::query()->count())->toBe(1);

    $chat->pressOn(1, 'bot.found.answers.stopped')->expectAlert('TXT-BOT-039')->expectKeyboardRemoved()->expectNothing();

    expect(FoundAnswer::query()->sole()->answer)->toBe(FoundAnswerType::Searching);
});

it('answers the older of two polls with the same trigger as outdated: the alert, its keyboard removed, no row (L1)', function (): void {
    $chat = pollAfterPause();
    Cache::forget(FoundAskPolicy::key(RadarScreens::user()));
    $chat->pressOn(0, 'bot.subs.buttons.resume');
    WizardHarness::skip($chat);
    $chat->pressOn(0, 'bot.subs.buttons.pause')->expectToast('bot.subs.paused')->expectEdit(RadarScreens::card('bot.subs.card.status_paused'))
        ->expectNew(['parts' => ['bot.found.question', 'bot.found.question_hint']], POLL_KEYBOARD);

    $chat->pressOn(1, 'bot.found.answers.stopped')->expectAlert('TXT-BOT-039')->expectKeyboardRemoved()->expectNothing();
    expect(FoundAnswer::query()->count())->toBe(0);

    $chat->pressOn(2, 'bot.found.answers.searching')->expectSilent()->expectEdit('bot.found.searching', []);
    expect(FoundAnswer::query()->sole()->answer)->toBe(FoundAnswerType::Searching);
});

it('does not reopen an answered poll when its pausing row is retried and sends the poll again (L2)', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $pause = $factory->callback(CallbackCodec::encode('sb', $radar->id, 'ps'), 5);
    $row = (new TelegramUpdate)->forceFill(['id' => 900, 'update_id' => $pause['update_id']]);
    app(UpdateRouter::class)->process($pause, $row);
    $poll = $api->result(2)['message_id'];

    $answer = $factory->callback(CallbackCodec::encode('fp', 'p', 'se'), $poll);
    app(UpdateRouter::class)->process($answer, (new TelegramUpdate)->forceFill(['id' => 901, 'update_id' => $answer['update_id']]));
    expect(FoundAnswer::query()->count())->toBe(1);

    Cache::forget('bot:replies:900');
    app(UpdateRouter::class)->process($pause, $row);
    $resent = $api->result(count($api->calls()) - 1)['message_id'];
    expect($api->calls()[count($api->calls()) - 1][0])->toBe('sendMessage')
        ->and(Cache::get(FoundPoll::openKey(RadarScreens::user()->id)))->toBeNull();

    $again = $factory->callback(CallbackCodec::encode('fp', 'p', 'st'), $resent);
    app(UpdateRouter::class)->process($again, (new TelegramUpdate)->forceFill(['id' => 902, 'update_id' => $again['update_id']]));

    expect(FoundAnswer::query()->count())->toBe(1)
        ->and(collect($api->calls())->last()[0])->toBe('editMessageReplyMarkup');
});

it('reopens the poll of a retried row that was never answered, on the message sent again', function (): void {
    $radar = RadarScreens::radar(RadarScreens::user());
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $pause = $factory->callback(CallbackCodec::encode('sb', $radar->id, 'ps'), 5);
    $row = (new TelegramUpdate)->forceFill(['id' => 900, 'update_id' => $pause['update_id']]);
    app(UpdateRouter::class)->process($pause, $row);
    Cache::forget('bot:replies:900');
    app(UpdateRouter::class)->process($pause, $row);
    $resent = $api->result(count($api->calls()) - 1)['message_id'];

    $answer = $factory->callback(CallbackCodec::encode('fp', 'p', 'se'), $resent);
    app(UpdateRouter::class)->process($answer, (new TelegramUpdate)->forceFill(['id' => 901, 'update_id' => $answer['update_id']]));

    expect(FoundAnswer::query()->sole()->answer)->toBe(FoundAnswerType::Searching);
});

it('takes no answer of the other trigger while a pause poll is open', function (): void {
    $chat = pollAfterPause();

    $chat->pressData(CallbackCodec::encode('fp', 'd', 'hm'))->expectAlert('TXT-BOT-039')->expectKeyboardRemoved()->expectNothing();

    expect(FoundAnswer::query()->count())->toBe(0)
        ->and(Cache::get(FoundPoll::openKey(RadarScreens::user()->id)))->toStartWith('p:');
});

it('keeps the poll marks in one key per user, and closes the open poll on the answer', function (): void {
    $chat = pollAfterPause();
    $user = RadarScreens::user()->id;
    expect(Cache::get(FoundPoll::openKey($user)))->toStartWith('p:');

    $chat->press('bot.found.answers.elsewhere')->expectSilent()->expectEdit(['parts' => ['bot.found.where', 'bot.found.where_hint']]);

    expect(Cache::get(FoundPoll::openKey($user)))->toBeNull()
        ->and(array_values(Cache::get(FoundPoll::marksKey($user))))->toBe(['el']);

    $chat->press('bot.found.where_options.olx')->expectSilent()->expectEdit('TXT-BOT-070', []);

    expect(array_values(Cache::get(FoundPoll::marksKey($user))))->toBe(['done']);
});

it('sends the reply as a new message when the poll can no longer be edited', function (): void {
    $chat = pollAfterPause();
    $chat->api()->answer('editMessageText', FakeBotApi::error(400, "Bad Request: message can't be edited"));

    $chat->press('bot.found.answers.here')->expectSilent()->expectEdit('TXT-BOT-070', [])->expectNew('TXT-BOT-070');

    expect(pollAnswerRows())->toHaveCount(1);
});

it('answers a forged poll argument as outdated', function (string $data): void {
    $chat = conversation();
    $chat->send('/subs')->expectNew('TXT-BOT-057');

    $chat->pressData($data)->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

    expect(FoundAnswer::query()->count())->toBe(0);
})->with(['k1:fp:x:hm', 'k1:fp:p:xx', 'k1:fp:w:hm', 'k1:fp:p', 'k1:fp:p:hm:1']);
