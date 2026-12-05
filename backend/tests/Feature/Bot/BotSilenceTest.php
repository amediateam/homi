<?php

use App\Enums\Telegram\ConversationKind;
use App\Enums\TelegramUpdateStatus;
use App\Models\TelegramUpdate;
use App\Services\Identity\UserResolver;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Updates\UpdateProcessor;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51 ends with a silent bot: through the application's own handler registry and the test run's sync queue, every
 * kind of update — commands, texts, voices, contacts, photos, buttons (well-formed, forged, of another version or of a
 * replaced conversation), membership changes, group messages, a flood over the limits, a failed update and input
 * while a conversation awaits it — makes no call that writes to a chat. Only the silent answer of a button
 * (`answerCallbackQuery` without text) reaches the Bot API; no outdated-button alert, no keyboard removal.
 */

it('sends nothing to a chat for any update while no handler is registered', function (): void {
    $this->freezeTime();
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $updates = [
        $factory->command('/start', 's_web'), $factory->command('/help'), $factory->command('/new'), $factory->command('/nosuch'),
        $factory->text('двушка'), $factory->voice(), $factory->contact(), $factory->photo('caption'),
        $factory->callback('k1:nw'), $factory->callback('garbage'), $factory->inlineCallback(), $factory->myChatMember('member'),
        $factory->editedMessage(), $factory->fromUser(UpdateFactory::FIRST_USER_ID + 1, 'en')->text('hi'),
    ];
    $group = (new UpdateFactory(600_000_001))->inGroup();
    $updates[] = $group->command('/start');
    $updates[] = $group->text('group words');

    foreach (range(1, 35) as $i) {
        $updates[] = $factory->command('/start');
    }

    foreach ($updates as $update) {
        $factory->post($update)->assertOk();
    }

    $row = TelegramUpdate::query()->where('update_id', $updates[0]['update_id'])->sole();
    app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));

    $answers = array_filter($api->calls(), fn (array $call): bool => $call[0] === 'answerCallbackQuery');
    expect(array_unique($api->methods()))->toBe(['answerCallbackQuery'])
        ->and(array_filter($answers, fn (array $call): bool => array_keys($call[1]) !== ['callback_query_id']))->toBe([])
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0);
});

it('stays silent for the paths of part B: outdated and forged buttons, and input while a conversation awaits it', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory(700_000_001);
    $store = ConversationStore::for(app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false)->id);
    $old = $store->begin(ConversationKind::WizardNew, 1001)->sid;
    $current = $store->begin(ConversationKind::WizardNew, 1002);
    $current->awaiting = 'amount';
    $store->update($current);
    $updates = [
        $factory->callback("k1:wz:{$old}:s3:any", 1001), $factory->callback("k1:wz:{$current->sid}:s3:any", 1002),
        $factory->callback('k2:nw'), $factory->callback(str_repeat('k', 65)), $factory->callback('k1:cd:256s:fv:1'),
        $factory->text('800'), $factory->voice(), $factory->contact(),
    ];

    foreach ($updates as $update) {
        $factory->post($update)->assertOk();
    }

    expect(array_unique($api->methods()))->toBe(['answerCallbackQuery'])
        ->and(array_filter($api->calls(), fn (array $call): bool => array_keys($call[1]) !== ['callback_query_id']))->toBe([])
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0);
});
