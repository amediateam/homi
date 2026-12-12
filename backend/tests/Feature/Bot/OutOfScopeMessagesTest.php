<?php

use App\Enums\Identity\BotChatState;
use App\Enums\TelegramUpdateStatus;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\GroupChatHandler;
use App\Telegram\Handlers\NonTextMessageHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Log;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 7 (BOT-022, BOT-055, BOT-057, BOT-058; BR-BOT-005, BR-BOT-006, BR-BOT-089): an unknown command is
 * silent while `dev027` is off, and so is a command addressed to another bot; a message the bot cannot read (a photo,
 * a sticker, a location, …; a contact while no handler takes it) gets TXT-BOT-043 with `➕ Новый радар`
 * and `✉️ Написать в поддержку` at most `bot.limits.out_of_scope_per_minute` times a user and minute; a service message
 * gets nothing. Since WP-55 a plain or forwarded text and a voice are queries (`FreeTextQuery`, `VoiceQuery`): while no
 * language model is configured — the test run's case — each gets the same reply every time, through the `llm` jobs. Group, supergroup and channel updates get no
 * reply and make no user; a button there is answered silently, and a `my_chat_member` that adds the bot makes it
 * leave once. No reply keyboard is ever sent; a location is never kept.
 */

beforeEach(function (): void {
    $this->freezeTime();
    config(['brand.bot_username' => 'homi_test_bot', 'brand.support_username' => 'homi_support_test']);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** @return array{0: string, 1: array<string, mixed>} the not-understood reply to the first user */
function notUnderstood(string $locale = 'ru'): array
{
    return ['sendMessage', [
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'text' => BotText::get('freetext.not_understood', [], $locale),
        'parse_mode' => 'HTML',
        'reply_markup' => ['inline_keyboard' => [
            [['text' => BotText::plain('buttons.new_radar', [], $locale), 'callback_data' => 'k1:nw']],
            [['text' => BotText::plain('buttons.write_support', [], $locale), 'url' => 'https://t.me/homi_support_test']],
        ]],
    ]];
}

/** @return array<string, array<string, mixed>> the content of each message kind the bot cannot read */
function unreadableContents(): array
{
    $file = ['file_id' => 'synthetic-file', 'file_unique_id' => 'f1'];
    $location = ['latitude' => 41.311081, 'longitude' => 69.240562];

    return [
        'sticker' => ['sticker' => $file + ['type' => 'regular', 'width' => 512, 'height' => 512, 'is_animated' => false, 'is_video' => false]],
        'animation' => ['animation' => $file + ['width' => 90, 'height' => 90, 'duration' => 2]],
        'video' => ['video' => $file + ['width' => 90, 'height' => 90, 'duration' => 2]],
        'video note' => ['video_note' => $file + ['length' => 90, 'duration' => 2]],
        'audio' => ['audio' => $file + ['duration' => 2]],
        'document' => ['document' => $file + ['file_name' => 'plan.pdf']],
        'location' => ['location' => $location],
        'venue' => ['venue' => ['location' => $location, 'title' => 'Synthetic place', 'address' => 'Synthetic street'], 'location' => $location],
        'poll' => ['poll' => ['id' => '1', 'question' => 'Synthetic?', 'options' => [], 'total_voter_count' => 0, 'is_closed' => false, 'is_anonymous' => true, 'type' => 'regular', 'allows_multiple_answers' => false]],
        'dice' => ['dice' => ['emoji' => '🎲', 'value' => 3]],
        'a forwarded post without text' => ['photo' => [$file + ['width' => 90, 'height' => 90]], 'forward_origin' => ['type' => 'channel', 'chat' => ['id' => -100_123, 'type' => 'channel', 'title' => 'Synthetic channel'], 'message_id' => 7, 'date' => 1_790_000_000]],
    ];
}

it('sends nothing for an unknown command or a command to another bot while dev027 is off', function (string $text): void {
    $this->factory->post($this->factory->text($text))->assertOk();

    expect($this->api->calls())->toBe([])
        ->and(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Done);
})->with(['/foo', '/foo payload', '/start@OtherBot', '/help@OtherBot', '/FOO', '/']);

it('hints at the commands for an unknown command while dev027 is on')->todo('DEV-027 is not approved; the flag stays off');

it('hints at the commands for /foo@<this bot> while dev027 is on, and stays silent for another bot')->todo('DEV-027 is not approved; the flag stays off');

it('answers a message it cannot read with the not-understood reply', function (array $content): void {
    $this->factory->post($this->factory->content($content))->assertOk();

    expect($this->api->calls())->toBe([notUnderstood()]);
})->with(fn (): array => array_map(fn (array $content): array => [$content], unreadableContents()));

it('answers a photo, a voice and a contact the same way, in the user\'s language', function (string $locale): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);

    foreach ([$factory->photo('caption'), $factory->voice(), $factory->contact()] as $update) {
        $factory->post($update)->assertOk();
        $this->travel(61)->seconds();
    }

    expect($this->api->calls())->toBe([notUnderstood($locale), notUnderstood($locale), notUnderstood($locale)]);
})->with(['ru', 'uz', 'en']);

it('answers at most once a minute per user for messages it cannot read, then again', function (): void {
    $other = (new UpdateFactory(800_000_001))->fromUser(UpdateFactory::FIRST_USER_ID + 1, 'ru');

    $this->factory->post($this->factory->photo())->assertOk();
    $this->factory->post($this->factory->content(unreadableContents()['video note']))->assertOk();
    $this->factory->post($this->factory->content(unreadableContents()['sticker']))->assertOk();
    $other->post($other->photo())->assertOk();
    $this->travel(61)->seconds();
    $this->factory->post($this->factory->photo())->assertOk();

    expect(array_map(fn (array $call): int => $call[1]['chat_id'], $this->api->calls()))
        ->toBe([UpdateFactory::FIRST_USER_ID, UpdateFactory::FIRST_USER_ID + 1, UpdateFactory::FIRST_USER_ID])
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0);
});

it('answers twenty stickers in a minute once', function (): void {
    foreach (range(1, 20) as $ignored) {
        $this->factory->post($this->factory->content(unreadableContents()['sticker']))->assertOk();
    }

    expect($this->api->calls())->toBe([notUnderstood()])
        ->and(TelegramUpdate::query()->where('status', TelegramUpdateStatus::Done->value)->count())->toBe(20);
});

it('reads the limit from bot.limits.out_of_scope_per_minute', function (): void {
    config(['bot.limits.out_of_scope_per_minute' => 2]);

    foreach (range(1, 3) as $ignored) {
        $this->factory->post($this->factory->photo())->assertOk();
    }

    expect($this->api->calls())->toHaveCount(2);
});

it('decides the limit once per ledger row, so a retry gives the same answer and counts nothing', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $context = fn (int $row): BotContext => new BotContext($user, 'ru', UpdateFactory::FIRST_USER_ID, 1, 1, null, IncomingUpdate::fromArray($this->factory->photo(), 'homi_test_bot'), app(TelegramBot::class), $row);
    $handler = app(NonTextMessageHandler::class);

    $first = $handler->handle($context(41), $context(41)->update);
    $retry = $handler->handle($context(41), $context(41)->update);
    $next = $handler->handle($context(42), $context(42)->update);
    $nextRetry = $handler->handle($context(42), $context(42)->update);

    expect($first)->toHaveCount(1)
        ->and($first[0])->toBeInstanceOf(SendMessage::class)
        ->and($retry)->toEqual($first)
        ->and($next)->toBe([])
        ->and($nextRetry)->toBe([]);
});

it('answers a plain or forwarded text every time as a query (WP-55) — the not-understood reply while no language model is configured', function (): void {
    $forwarded = $this->factory->text('двушка в Юнусабаде');
    $forwarded['message']['forward_origin'] = ['type' => 'hidden_user', 'sender_user_name' => 'Synthetic', 'date' => 1_790_000_000];

    foreach ([$this->factory->text('привет'), $this->factory->text('привет'), $forwarded, $this->factory->text('2')] as $update) {
        $this->factory->post($update)->assertOk();
    }

    expect($this->api->calls())->toBe(array_fill(0, 4, notUnderstood()));
});

it('sends nothing for a service message without user content', function (array $content): void {
    $this->factory->post($this->factory->content($content))->assertOk();

    expect($this->api->calls())->toBe([])
        ->and(User::query()->sole()->bot_chat_state)->toBe(BotChatState::Active);
})->with([
    'write access allowed' => [['write_access_allowed' => ['from_request' => true]]],
    'a pinned message' => [['pinned_message' => ['message_id' => 3, 'date' => 1_790_000_000, 'chat' => ['id' => UpdateFactory::FIRST_USER_ID, 'type' => 'private']]]],
    'web app data' => [['web_app_data' => ['data' => 'x', 'button_text' => 'y']]],
    'nothing at all' => [[]],
]);

it('never sends a reply keyboard and keeps no location after processing', function (): void {
    $this->factory->post($this->factory->content(unreadableContents()['location']))->assertOk();
    $this->travel(61)->seconds();
    $this->factory->post($this->factory->content(unreadableContents()['venue']))->assertOk();

    $markups = array_map(fn (array $call): mixed => $call[1]['reply_markup'] ?? null, $this->api->calls());
    expect($this->api->calls())->toHaveCount(2)
        ->and(array_filter($markups, fn (mixed $markup): bool => ! is_array($markup) || array_keys($markup) !== ['inline_keyboard']))->toBe([])
        ->and(json_encode(TelegramUpdate::query()->pluck('payload')->all()))->not->toContain('latitude')
        ->and(json_encode(TelegramUpdate::query()->pluck('payload')->all()))->not->toContain('41.31');
});

/** A sender in a group chat of the given type, its update ids apart from the private chat's. */
function groupFactory(string $type = 'supergroup', int $groupId = UpdateFactory::GROUP_ID, int $firstUpdateId = 600_000_001): UpdateFactory
{
    return (new UpdateFactory($firstUpdateId))->fromUser(UpdateFactory::FIRST_USER_ID + 5, 'ru')->inGroup($groupId, $type);
}

/** @return list<int> the chats the bot left, in order */
function leftChats(FakeBotApi $api): array
{
    return array_map(fn (array $call): int => $call[1]['chat_id'], array_values(array_filter($api->calls(), fn (array $call): bool => $call[0] === 'leaveChat')));
}

it('makes no user and sends no message for a group, supergroup or channel update; leaves a group it is still in once', function (string $type, int $leaves): void {
    $group = groupFactory($type);

    foreach ([$group->command('/start'), $group->command('/help'), $group->command('/foo'), $group->text('двушка'), $group->photo(), $group->voice(), $group->content(unreadableContents()['location'])] as $update) {
        $group->post($update)->assertOk();
    }

    expect(array_column($this->api->calls(), 0))->toBe(array_fill(0, $leaves, 'leaveChat'))
        ->and(User::query()->count())->toBe(0)
        ->and(TelegramUpdate::query()->where('status', '!=', TelegramUpdateStatus::Done->value)->count())->toBe(0);
})->with(['group' => ['group', 1], 'supergroup' => ['supergroup', 1], 'channel' => ['channel', 0]]);

it('answers a button pressed in a group silently, every time', function (): void {
    $group = groupFactory();
    $first = $group->callback('k1:lg:uz', 9);
    $second = $group->callback('k1:nw', 9);

    $group->post($first)->assertOk();
    $group->post($second)->assertOk();

    expect($this->api->calls())->toBe([
        ['answerCallbackQuery', ['callback_query_id' => $first['callback_query']['id']]],
        ['leaveChat', ['chat_id' => UpdateFactory::GROUP_ID]],
        ['answerCallbackQuery', ['callback_query_id' => $second['callback_query']['id']]],
    ])->and(User::query()->count())->toBe(0);
});

it('leaves a group, supergroup or channel once when added to it', function (string $type, string $status): void {
    $group = groupFactory($type);

    $group->post($group->myChatMember($status, $status === 'restricted' ? true : null))->assertOk();
    $group->post($group->myChatMember($status, $status === 'restricted' ? true : null))->assertOk();

    expect($this->api->calls())->toBe([['leaveChat', ['chat_id' => UpdateFactory::GROUP_ID]]])
        ->and(User::query()->count())->toBe(0);
})->with(['group', 'supergroup', 'channel'])->with(['member', 'administrator', 'restricted']);

it('leaves when an anonymous admin adds it', function (): void {
    $group = groupFactory();

    $group->post($group->myChatMember('administrator', anonymous: true))->assertOk();

    expect(leftChats($this->api))->toBe([UpdateFactory::GROUP_ID])
        ->and(User::query()->count())->toBe(0);
});

it('ignores any other update of a bot sender, the private chat\'s membership update included', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $group = groupFactory();
    $update = $group->text('bot words');
    $update['message']['from']['is_bot'] = true;
    $private = $this->factory->myChatMember('kicked');
    $private['my_chat_member']['from']['is_bot'] = true;

    $group->post($update)->assertOk();
    $this->factory->post($private)->assertOk();

    expect($this->api->calls())->toBe([])
        ->and($user->fresh()?->bot_chat_state)->toBe(BotChatState::Active)
        ->and(User::query()->count())->toBe(1);
});

it('does not leave on its own departure, a kick, or a restriction that keeps it out', function (string $status, ?bool $isMember): void {
    $group = groupFactory();

    $group->post($group->myChatMember($status, $isMember))->assertOk();

    expect($this->api->calls())->toBe([]);
})->with(['left' => ['left', null], 'kicked' => ['kicked', null], 'restricted, not a member' => ['restricted', false], 'restricted, no flag' => ['restricted', null]]);

it('leaves at most a fixed number of chats a minute, and a capped chat on a later update', function (): void {
    $cap = GroupChatHandler::LEAVES_PER_MINUTE;

    foreach (range(1, $cap + 1) as $i) {
        $group = groupFactory('supergroup', UpdateFactory::GROUP_ID - $i, 600_000_000 + $i * 10);
        $group->post($group->myChatMember('member'))->assertOk();
    }

    $capped = groupFactory('supergroup', UpdateFactory::GROUP_ID - $cap - 1, 700_000_001);
    $capped->post($capped->text('still here'))->assertOk();
    $before = leftChats($this->api);
    $this->travel(61)->seconds();
    $capped->post($capped->text('still here'))->assertOk();

    expect($before)->toHaveCount($cap)
        ->and($before)->not->toContain(UpdateFactory::GROUP_ID - $cap - 1)
        ->and(array_slice(leftChats($this->api), $cap))->toBe([UpdateFactory::GROUP_ID - $cap - 1]);
});

it('leaves on the next update after a refused leave, and not after "not a member"', function (array $refusal, array $expected): void {
    $this->api->answer('leaveChat', $refusal);
    $group = groupFactory();

    $group->post($group->myChatMember('member'))->assertOk();
    $group->post($group->text('still here'))->assertOk();
    $group->post($group->text('still here'))->assertOk();

    expect(leftChats($this->api))->toBe($expected);
})->with([
    'too many requests' => [FakeBotApi::tooManyRequests(60), [UpdateFactory::GROUP_ID, UpdateFactory::GROUP_ID]],
    'a server error' => [FakeBotApi::error(502, 'Bad Gateway'), [UpdateFactory::GROUP_ID, UpdateFactory::GROUP_ID]],
    'not a member' => [FakeBotApi::error(403, 'Forbidden: bot is not a member of the supergroup chat'), [UpdateFactory::GROUP_ID]],
    'kicked' => [FakeBotApi::error(403, 'Forbidden: bot was kicked from the supergroup chat'), [UpdateFactory::GROUP_ID]],
]);

it('logs a refused leave by its class only and blocks nobody', function (): void {
    $this->api->answer('leaveChat', FakeBotApi::error(403, 'Forbidden: bot was kicked from the supergroup chat'));
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.json_encode($message->context);
    });
    $group = groupFactory();

    $group->post($group->myChatMember('member'))->assertOk();

    expect(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and(User::query()->count())->toBe(0)
        ->and(implode("\n", $logged))->toContain('bot.group.leave_failed')
        ->and(implode("\n", $logged))->not->toContain((string) UpdateFactory::GROUP_ID)
        ->and(implode("\n", $logged))->not->toContain('kicked from');
});
