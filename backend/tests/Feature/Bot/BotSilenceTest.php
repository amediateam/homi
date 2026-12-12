<?php

use App\Enums\Telegram\ConversationKind;
use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Support\Facades\Bus;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51 ended with a silent bot; WP-52 registers `/start`, `/app`, `/help`, `/ping`, the language and interim buttons,
 * the interim commands, the membership handler, the message fallback and the group handler. Through the application's
 * own registry and the test run's sync queue, the updates WP-52 leaves silent still make no call to the Bot API: an
 * unknown command while `dev027` is off, a command to another bot, an edited message, a service message, group
 * messages (from a sender the bot has never seen, who gets no user row; the bot only leaves the group, once), a
 * membership change of the private chat, and the failure of a group or membership update. A button WP-52 does not own — forged, of another version, of an
 * old or the current wizard — gets the outdated alert and its keyboard removed, a button of an inline message the
 * silent answer: no message in any case. While a conversation awaits input and no input handler of WP-54 … WP-56 is
 * registered, the input is an ordinary message: a text and a voice are WP-55's queries, which answer the not-understood
 * reply while no language model is configured, and a contact gets the reply of section 7 within its minute. Texts,
 * voices, contacts and photos outside a conversation are covered by `OutOfScopeMessagesTest` and WP-55's tests.
 */

beforeEach(function (): void {
    $this->freezeTime();
    Bus::fake([RefreshWelcomeCounters::class]);
});

it('sends nothing for an update WP-52 leaves silent', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $updates = [
        $factory->command('/nosuch'), $factory->command('/start@OtherBot'), $factory->editedMessage(), $factory->myChatMember('member'),
        $factory->writeAccessAllowed(), $factory->fromUser(UpdateFactory::FIRST_USER_ID + 1, 'en')->text('/start@OtherBot hi'),
    ];
    $group = (new UpdateFactory(600_000_001))->fromUser(UpdateFactory::FIRST_USER_ID + 5, 'ru')->inGroup();
    $updates[] = $groupStart = $group->command('/start');
    $updates[] = $group->text('group words');
    $updates[] = $kick = $factory->myChatMember('kicked');

    foreach ($updates as $update) {
        $factory->post($update)->assertOk();
    }

    foreach ([$groupStart, $kick] as $update) {
        $row = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
        app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));
    }

    expect($api->calls())->toBe([['leaveChat', ['chat_id' => UpdateFactory::GROUP_ID]]])
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0)
        ->and(User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID + 5)->exists())->toBeFalse();
});

it('answers a button the bot does not own with the outdated alert or silently, and sends no message', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory(800_000_001);
    $store = ConversationStore::for(app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false)->id);
    $old = $store->begin(ConversationKind::WizardNew, 1001)->sid;
    $current = $store->begin(ConversationKind::WizardNew, 1002)->sid;
    $updates = [
        'old wizard' => [$factory->callback("k1:wz:{$old}:s3:any", 1001), true],
        'current wizard' => [$factory->callback("k1:wz:{$current}:s3:any", 1002), true],
        'another version' => [$factory->callback('k2:nw', 1003), true],
        'too long' => [$factory->callback(str_repeat('k', 65), 1004), true],
        'an unknown operation' => [$factory->callback('k1:cd:256s:zz:1', 1005), true],
        'garbage' => [$factory->callback('garbage', 1006), true],
        'an inline message' => [$factory->inlineCallback(), false],
    ];

    foreach ($updates as $name => [$update, $alert]) {
        $before = count($api->calls());
        $factory->post($update)->assertOk();
        $calls = array_slice($api->calls(), $before);
        $expected = [['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]]];

        if ($alert) {
            $expected = [
                ['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id'], 'text' => BotText::plain('stale.alert', [], 'ru'), 'show_alert' => true]],
                ['editMessageReplyMarkup', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => $update['callback_query']['message']['message_id'], 'reply_markup' => ['inline_keyboard' => []]]],
            ];
        }

        expect($calls)->toBe($expected, $name);
    }

    expect($api->methods())->not->toContain('sendMessage')
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0);
});

it('answers input while a conversation awaits it as an ordinary message while no input handler is registered for it', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory(700_000_001);
    $store = ConversationStore::for(app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false)->id);
    $current = $store->begin(ConversationKind::WizardNew, 1002);
    $current->awaiting = 'no_handler_yet';
    $store->update($current);

    foreach ([$factory->text('800'), $factory->voice()] as $update) {
        $factory->post($update)->assertOk();
    }

    expect(array_column(array_column($api->calls(), 1), 'text'))->toBe([
        BotText::get('freetext.not_understood', [], 'ru'),
        BotText::get('freetext.not_understood', [], 'ru'),
    ])
        ->and($store->current()?->sid)->toBe($current->sid)
        ->and($store->current()?->awaiting)->toBe('no_handler_yet');

    // The contact goes to its own handler (WP-56): outside the owner conversation the sender's own contact opens the
    // owner check (S6), which, as every conversation start, replaces the waiting one; nothing is stored.
    $factory->post($factory->contact())->assertOk();

    expect(array_column(array_column($api->calls(), 1), 'text')[2] ?? null)->toBe(BotText::get('owner.intro', [], 'ru'))
        ->and($store->current()?->kind)->toBe(ConversationKind::Owner)
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0);
});
