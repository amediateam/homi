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
 * WP-51 ended with a silent bot; WP-52 part A registers `/start`, the interim commands and button, and the membership
 * handler. Through the application's own registry and the test run's sync queue, every update part A does not
 * register still makes no call to the Bot API: a command outside the interim list, texts, voices, contacts, photos,
 * edited messages, group messages (from a sender the bot has never seen, who gets no user row), a membership change,
 * the failure of a group or membership update, and input while a conversation awaits it. A button part A does not
 * own — forged, of another version, of an old or the current wizard — gets the outdated alert and its keyboard
 * removed, a button of an inline message the silent answer: no message in any case. The replies of part B (unknown
 * command, non-text messages, group chats) replace these cases as it lands.
 */

beforeEach(function (): void {
    $this->freezeTime();
    Bus::fake([RefreshWelcomeCounters::class]);
});

it('sends nothing for an update part A does not register', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $updates = [
        $factory->command('/nosuch'), $factory->command('/start@OtherBot'), $factory->text('двушка'), $factory->voice(),
        $factory->contact(), $factory->photo('caption'), $factory->editedMessage(), $factory->myChatMember('member'),
        $factory->writeAccessAllowed(), $factory->fromUser(UpdateFactory::FIRST_USER_ID + 1, 'en')->text('hi'),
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

    expect($api->calls())->toBe([])
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0)
        ->and(User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID + 5)->exists())->toBeFalse();
});

it('answers a button part A does not own with the outdated alert or silently, and sends no message', function (): void {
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
        'an unknown action' => [$factory->callback('k1:cd:256s:fv:1', 1005), true],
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

it('sends nothing for input while a conversation awaits it', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory(700_000_001);
    $store = ConversationStore::for(app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false)->id);
    $current = $store->begin(ConversationKind::WizardNew, 1002);
    $current->awaiting = 'amount';
    $store->update($current);

    foreach ([$factory->text('800'), $factory->voice(), $factory->contact()] as $update) {
        $factory->post($update)->assertOk();
    }

    expect($api->calls())->toBe([])
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0);
});
