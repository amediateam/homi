<?php

use App\Models\TelegramUpdate;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\UpdateRouter;
use Illuminate\Support\Facades\Cache;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-54 step 7, feature test 5: the typed amount (BOT-042, BOT-043, BR-BOT-035, BR-BOT-051, BR-BOT-055). The prompt,
 * an accepted number, refusals as new messages, bounds, Back, other messages while waiting, expiry, once per ledger
 * row. The edit-mode return to the review lands with part B; DEV-029's extras are `todo`.
 */

beforeEach(function (): void {
    $this->reference = WizardHarness::install();
});

/** The wizard on the amount prompt of Tashkent's long rent (a flat, any rooms, the whole city). */
function amountPrompt(): Conversation
{
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)');
    $chat->press('✍️ Своя сумма')->expectSilent()->expectEdit('TXT-BOT-021', [['bot.buttons.back', 'bot.wizard.cancel']]);

    return $chat;
}

/** The calls the bot made since `$from`, as [method, params]. */
function amountCalls(Conversation $chat, int $from): array
{
    return array_slice($chat->api()->calls(), $from);
}

it('replaces the budget step with the prompt and waits for the amount', function (): void {
    amountPrompt();

    expect(WizardHarness::store()->current()?->awaiting)->toBe('amount')
        ->and(WizardHarness::state()?->step)->toBe('budget');
});

it('takes 650: the prompt loses its keyboard, step 6 arrives as a new message, and later presses edit that one', function (): void {
    $chat = amountPrompt();
    $prompt = WizardHarness::store()->current()?->messageId;
    $from = count($chat->api()->calls());
    $chat->send('650');
    $calls = amountCalls($chat, $from);

    expect(array_column($calls, 0))->toBe(['editMessageReplyMarkup', 'sendMessage'])
        ->and($calls[0][1]['message_id'])->toBe($prompt)
        ->and($calls[0][1]['reply_markup'] ?? ['inline_keyboard' => []])->toBe(['inline_keyboard' => []]);

    WizardHarness::skip($chat);
    $owner = WizardHarness::store()->current()?->messageId;

    expect($owner)->not->toBe($prompt)
        ->and(WizardHarness::filters())->toMatchArray(['price_max' => 650])
        ->and(WizardHarness::store()->current()?->awaiting)->toBeNull()
        ->and(WizardHarness::state()?->step)->toBe('owner')
        ->and(WizardHarness::lastText($chat))->toContain('шаг 6 из 8');

    $chat->press('bot.wizard.owner.owners')->expectSilent();
    $edit = $chat->api()->calls()[array_key_last($chat->api()->calls())];

    expect($edit[0])->toBe('editMessageText')
        ->and($edit[1]['message_id'])->toBe($owner);

    WizardHarness::skip($chat);
    WizardHarness::then($chat, 'bot.buttons.back', 'bot.buttons.back');

    expect(WizardHarness::state()?->step)->toBe('budget')
        ->and(WizardHarness::lastKeyboard($chat)[3])->toBe(['✅ ✍️ Своя сумма', 'Не важно']);
});

it('answers anything else with a new TXT-BOT-022 each time and keeps waiting', function (string $text): void {
    $chat = amountPrompt();
    $chat->send($text)->expectNew('TXT-BOT-022', [])->expectNothing();
    $chat->send($text)->expectNew('TXT-BOT-022', [])->expectNothing();

    expect(WizardHarness::store()->current()?->awaiting)->toBe('amount')
        ->and(WizardHarness::filters()['price_max'])->toBeNull();
})->with(['примерно шестьсот', '0', '-5', '600 700', '10000001', '99999999999', '1 000,5', '650$']);

it('takes the upper bound amount.max_usd and refuses one more', function (): void {
    config(['bot.amount.max_usd' => 5000]);
    $chat = amountPrompt();
    $chat->send('5001')->expectNew('TXT-BOT-022', []);
    $chat->send('5000');
    WizardHarness::skip($chat);

    expect(WizardHarness::filters()['price_max'])->toBe(5000);
});

it('answers a voice, a photo or a contact while waiting with TXT-BOT-022', function (string $kind): void {
    $chat = amountPrompt();
    match ($kind) {
        'voice' => $chat->sendVoice(),
        'photo' => $chat->sendPhoto(),
        'contact' => $chat->sendContact(),
    };
    $chat->expectNew('TXT-BOT-022', [])->expectNothing();

    expect(WizardHarness::store()->current()?->awaiting)->toBe('amount');
})->with(['voice', 'photo', 'contact']);

it('goes Back from the prompt to the budget step and stops waiting', function (): void {
    $chat = amountPrompt();
    $chat->press('bot.buttons.back')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '5', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-018',
        ['bot.wizard.budget.median_month', ['city' => 'Ташкент', 'price' => '$700']], 'TXT-BOT-020',
    ]]);

    expect(WizardHarness::store()->current()?->awaiting)->toBeNull();

    $chat->send('650')->expectNew('TXT-BOT-043');
});

it('cancels from the prompt', function (): void {
    $chat = amountPrompt();
    $chat->press('bot.wizard.cancel')->expectSilent()->expectEdit('TXT-BOT-026', []);

    expect(WizardHarness::store()->current())->toBeNull();
});

it('leaves a number typed after the conversation expired to the message handlers', function (): void {
    $chat = amountPrompt();
    $chat->wait(31);
    $from = count($chat->api()->calls());
    $chat->send('650');
    WizardHarness::skip($chat);

    expect(WizardHarness::store()->current())->toBeNull()
        ->and(array_column(amountCalls($chat, $from), 0))->not->toContain('editMessageReplyMarkup')
        ->and(collect(amountCalls($chat, $from))->pluck('1.text')->implode(' '))->not->toContain('шаг 6');
});

it('stores no typed text (BR-BOT-055)', function (): void {
    $chat = amountPrompt();
    $chat->send('примерно шестьсот')->expectNew('TXT-BOT-022', []);
    $stored = json_encode(WizardHarness::store()->current()?->toArray(), JSON_UNESCAPED_UNICODE);

    expect($stored)->not->toContain('шестьсот');
});

it('answers an accepted amount once per ledger row: a retry repeats the replies, sets nothing twice', function (): void {
    $chat = amountPrompt();
    $update = (new UpdateFactory(910_000_001))->text('650');
    $from = count($chat->api()->calls());
    $row = (new TelegramUpdate)->forceFill(['id' => 9301, 'update_id' => $update['update_id']]);

    app(UpdateRouter::class)->process($update, $row);
    $first = amountCalls($chat, $from);
    $owner = WizardHarness::store()->current()?->messageId;
    Cache::forget('bot:replies:9301');
    app(UpdateRouter::class)->process($update, $row);
    $second = array_slice(amountCalls($chat, $from), count($first));

    expect(array_column($first, 0))->toBe(['editMessageReplyMarkup', 'sendMessage'])
        ->and(array_column($second, 0))->toBe(['editMessageReplyMarkup', 'sendMessage'])
        ->and($second[1][1]['text'])->toBe($first[1][1]['text'])
        ->and(WizardHarness::filters()['price_max'])->toBe(650)
        ->and(WizardHarness::state()?->step)->toBe('owner')
        ->and(WizardHarness::store()->current()?->messageId)->toBe($chat->api()->result(count($chat->api()->calls()) - 1)['message_id'] ?? null)
        ->and($owner)->not->toBeNull();

    WizardHarness::skip($chat);
});

it('answers a refused amount once per ledger row: a retry repeats the error and changes nothing', function (): void {
    $chat = amountPrompt();
    $factory = new UpdateFactory(920_000_001);
    $bad = $factory->text('шестьсот');
    $from = count($chat->api()->calls());
    $row = (new TelegramUpdate)->forceFill(['id' => 9401, 'update_id' => $bad['update_id']]);

    app(UpdateRouter::class)->process($bad, $row);
    Cache::forget('bot:replies:9401');
    app(UpdateRouter::class)->process($bad, $row);

    expect(array_column(amountCalls($chat, $from), 0))->toBe(['sendMessage', 'sendMessage'])
        ->and(WizardHarness::store()->current()?->awaiting)->toBe('amount');

    WizardHarness::skip($chat);
    $good = $factory->text('700');
    app(UpdateRouter::class)->process($good, (new TelegramUpdate)->forceFill(['id' => 9402, 'update_id' => $good['update_id']]));

    expect(WizardHarness::filters()['price_max'])->toBe(700);
    WizardHarness::skip($chat);
});

it('changes nothing when an older row is retried after a newer one applied', function (): void {
    $chat = amountPrompt();
    $factory = new UpdateFactory(930_000_001);
    $older = $factory->text('650');
    $newer = $factory->text('700');

    app(UpdateRouter::class)->process($newer, (new TelegramUpdate)->forceFill(['id' => 9502, 'update_id' => $newer['update_id']]));
    app(UpdateRouter::class)->process($older, (new TelegramUpdate)->forceFill(['id' => 9501, 'update_id' => $older['update_id']]));

    expect(WizardHarness::filters()['price_max'])->toBe(700);
    WizardHarness::skip($chat);
});

it('answers the outdated form when the draft no longer passes the normaliser, and ends the wait', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Чиланзар', 'Готово (1)');
    $chat->press('✍️ Своя сумма')->expectSilent()->expectEdit('TXT-BOT-021');
    $prompt = WizardHarness::store()->current()?->messageId;
    $this->reference->drop = ['chilonzor'];
    $from = count($chat->api()->calls());
    $chat->send('650');
    $calls = array_slice($chat->api()->calls(), $from);

    expect(array_column($calls, 0))->toBe(['editMessageReplyMarkup', 'sendMessage'])
        ->and($calls[0][1]['message_id'])->toBe($prompt)
        ->and($calls[1][1]['text'])->toBe(BotText::get('stale.alert'))
        ->and(WizardHarness::store()->current())->toBeNull();

    WizardHarness::skip($chat);
});

it('takes a command while waiting as a refused amount: TXT-BOT-022, the command does not run, the wait goes on (LB-BOT-018)', function (string $command): void {
    $chat = amountPrompt();
    $chat->send($command)->expectNew('TXT-BOT-022', [])->expectNothing();

    expect(WizardHarness::store()->current()?->awaiting)->toBe('amount');
})->with(['/start', '/new', '/help']);

it('lets a command run with bot.dev029 on', function (): void {
    $chat = amountPrompt();
    config(['bot.dev029' => true]);
    $from = count($chat->api()->calls());
    $chat->send('/new');
    WizardHarness::skip($chat);

    expect(array_column(array_slice($chat->api()->calls(), $from), 0))->toBe(['sendMessage'])
        ->and(WizardHarness::store()->current()?->awaiting)->toBeNull()
        ->and(WizardHarness::state()?->step)->toBe('deal');
});

it('throttles bot.radar.soon for a photo sent to the amount while radars are off, as for a text', function (): void {
    $chat = amountPrompt();
    config(['radar.creation_enabled' => false]);
    $chat->sendPhoto()->expectNew('bot.radar.soon');
    $chat->sendPhoto()->expectNothing();
    $chat->send('650')->expectNothing();
});

it('edits one error message in place and lets a command end the wait (DEV-029)', function (): void {})->todo();
it('returns to the review as a new message in an edit mode (part B)', function (): void {})->todo();

it('answers a second tap on ✍️ Своя сумма silently and keeps the prompt with Back and Cancel (double tap)', function (): void {
    $chat = amountPrompt();
    $sid = WizardHarness::store()->current()?->sid;
    $filters = WizardHarness::filters();

    $chat->pressData("k1:wz:{$sid}:am")->expectSilent()->expectEdit('TXT-BOT-021', [['bot.buttons.back', 'bot.wizard.cancel']])->expectNothing();

    expect(WizardHarness::state()?->awaiting)->toBe('amount')
        ->and(WizardHarness::state()?->step)->toBe('budget')
        ->and(WizardHarness::filters())->toBe($filters);
    $chat->send('650');
    WizardHarness::skip($chat);

    expect(WizardHarness::state()?->step)->toBe('owner')
        ->and(WizardHarness::state()?->awaiting)->toBeNull();
});

it('runs /start under its own registration when radars are switched off during the wait', function (): void {
    $chat = amountPrompt();
    config(['radar.creation_enabled' => false]);

    $chat->send('/start');

    expect(WizardHarness::lastText($chat))->toContain(BotText::plain('bot.welcome.heading'))
        ->not->toContain(BotText::plain('bot.radar.soon'));
});
