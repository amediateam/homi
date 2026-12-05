<?php

use App\Enums\Telegram\ConversationKind;
use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Telegram\Conversations\ConversationStore;
use Illuminate\Support\Facades\Bus;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51 ended with a silent bot; WP-52 part A registers `/start`, the interim commands and button, and the membership
 * handler. Through the application's own registry and the test run's sync queue, every update part A does not
 * register still makes no call to the Bot API: a command outside the interim list, texts, voices, contacts, photos,
 * edited messages, group messages, a membership change, and input while a conversation awaits it. The replies of part
 * B (unknown command, non-text messages, group chats) replace these cases as it lands.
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
    $group = (new UpdateFactory(600_000_001))->inGroup();
    $updates[] = $group->command('/start');
    $updates[] = $group->text('group words');

    foreach ($updates as $update) {
        $factory->post($update)->assertOk();
    }

    expect($api->calls())->toBe([])
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0)
        ->and(User::query()->whereNotIn('telegram_user_id', [UpdateFactory::FIRST_USER_ID, UpdateFactory::FIRST_USER_ID + 1])->count())->toBe(0);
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
