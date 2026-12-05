<?php

use App\Enums\Identity\BotChatState;
use App\Events\Identity\SettingsChanged;
use App\Events\Telegram\ChatUnreachable;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Listeners\Telegram\SyncBotCommandsOnLocaleChange;
use App\Models\User;
use App\Services\Identity\SettingsService;
use App\Services\Telegram\BotCommandList;
use App\Services\Telegram\LanguageSwitcher;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\LanguageCallback;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\WelcomeRenderer;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 4 (BTN-003, BR-BOT-013 … 015): a language button of the welcome saves the locale through
 * `SettingsService::patch`, answers silently and edits the same message into the welcome of the new language; the
 * chat's command menu follows (`BotCommandList::syncChat`: one `setMyCommands` with the chat scope, none when the chat
 * already shows that list or the default scope's variant of the client's language, never for a chat that is not
 * `active`). `SettingsChanged` is faked here, so each case shows what the switch itself does; the queued listener has
 * its own cases.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot']);
    Bus::fake([RefreshWelcomeCounters::class]);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** @return array<string, mixed> the parameters of a `setMyCommands` for the first user's chat in a language */
function chatMenu(string $locale): array
{
    return ['commands' => app(BotCommandList::class)->for($locale), 'scope' => ['type' => 'chat', 'chat_id' => UpdateFactory::FIRST_USER_ID]];
}

/** @return list<array{0: string, 1: array<string, mixed>}> */
function callsOf(FakeBotApi $api, string $method): array
{
    return array_values(array_filter($api->calls(), fn (array $call): bool => $call[0] === $method));
}

it('saves the locale, sets the chat menu, answers silently and edits the pressed welcome into the new language', function (): void {
    Event::fake([SettingsChanged::class]);
    $update = $this->factory->callback('k1:lg:uz', 501);

    $this->factory->post($update)->assertOk();

    $user = User::query()->sole();
    $welcome = app(WelcomeRenderer::class)->message($user, 'uz');
    expect($this->api->calls())->toBe([
        ['setMyCommands', chatMenu('uz')],
        ['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]],
        ['editMessageText', [
            'chat_id' => UpdateFactory::FIRST_USER_ID,
            'message_id' => 501,
            'text' => $welcome->text->toHtml(),
            'parse_mode' => 'HTML',
            'reply_markup' => $welcome->keyboard?->toArray(),
        ]],
    ])
        ->and(app(SettingsService::class)->get($user)->locale->value)->toBe('uz')
        ->and(app(SettingsService::class)->get($user)->localeChosen)->toBeTrue()
        ->and([$user->bot_commands_locale, $user->bot_commands_version])->toBe(['uz', app(BotCommandList::class)->version()])
        ->and(array_column($welcome->keyboard?->toArray()['inline_keyboard'][2] ?? [], 'callback_data'))->toBe(['k1:lg:ru', 'k1:lg:en']);
    $this->api->assertNoViolations();
    Event::assertDispatched(SettingsChanged::class, fn (SettingsChanged $event): bool => $event->userId === $user->id && $event->keys === ['locale']);
});

it('sets no menu again on a repeated press', function (): void {
    Event::fake([SettingsChanged::class]);

    $this->factory->post($this->factory->callback('k1:lg:uz', 501))->assertOk();
    $this->factory->post($this->factory->callback('k1:lg:uz', 501))->assertOk();

    expect(callsOf($this->api, 'setMyCommands'))->toHaveCount(1)
        ->and(callsOf($this->api, 'editMessageText'))->toHaveCount(2);
});

it('switches the menu back when the first language is pressed again', function (): void {
    Event::fake([SettingsChanged::class]);

    $this->factory->post($this->factory->callback('k1:lg:uz', 501))->assertOk();
    $this->factory->post($this->factory->callback('k1:lg:ru', 501))->assertOk();

    expect(array_column(callsOf($this->api, 'setMyCommands'), 1))->toBe([chatMenu('uz'), chatMenu('ru')])
        ->and(User::query()->sole()->bot_commands_locale)->toBe('ru');
});

it('sets no menu when the chosen language is the default-scope variant of the client and nothing is stored', function (): void {
    Event::fake([SettingsChanged::class]);
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'en');

    $factory->post($factory->callback('k1:lg:en', 501))->assertOk();

    expect(callsOf($this->api, 'setMyCommands'))->toBe([])
        ->and(User::query()->sole()->bot_commands_locale)->toBeNull()
        ->and(callsOf($this->api, 'editMessageText'))->toHaveCount(1);
});

it('marks the chat blocked and keeps the locale when the menu is refused with ChatUnreachable', function (): void {
    Event::fake([SettingsChanged::class]);
    $this->api->answer('setMyCommands', FakeBotApi::error(403, 'Forbidden: bot was blocked by the user'));
    $seen = [];
    Event::listen(ChatUnreachable::class, function (ChatUnreachable $event) use (&$seen): void {
        $seen[] = $event->userId;
    });

    $this->factory->post($this->factory->callback('k1:lg:uz', 501))->assertOk();

    $user = User::query()->sole();
    expect($user->bot_chat_state)->toBe(BotChatState::Blocked)
        ->and([$user->bot_commands_locale, $user->bot_commands_version])->toBe([null, null])
        ->and(app(SettingsService::class)->get($user)->locale->value)->toBe('uz')
        ->and($seen)->toBe([$user->id]);
});

it('keeps the columns and the switch when the menu call fails otherwise', function (): void {
    Event::fake([SettingsChanged::class]);
    $this->api->answer('setMyCommands', FakeBotApi::error(400, 'Bad Request: synthetic refusal'));

    $this->factory->post($this->factory->callback('k1:lg:uz', 501))->assertOk();

    $user = User::query()->sole();
    expect($user->bot_chat_state)->toBe(BotChatState::Active)
        ->and($user->bot_commands_locale)->toBeNull()
        ->and(callsOf($this->api, 'editMessageText'))->toHaveCount(1);
});

it('calls setMyCommands with no database transaction open', function (): void {
    Event::fake([SettingsChanged::class]);
    $baseline = DB::transactionLevel();
    $levels = [];
    $this->api->during('setMyCommands', function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    $this->factory->post($this->factory->callback('k1:lg:uz', 501))->assertOk();
    app(BotCommandList::class)->applyToChat(User::query()->sole(), 'en');

    expect($levels)->toBe([$baseline, $baseline]);
});

it('catches up with presses made during a slow call: few calls, and the menu of the last press', function (): void {
    Event::fake([SettingsChanged::class]);
    $codes = array_map(fn (int $i): string => $i % 2 === 0 ? 'uz' : 'en', range(0, 19));
    $pressed = false;
    $this->api->during('setMyCommands', function () use (&$pressed, $codes): void {
        if ($pressed) {
            return;
        }

        $pressed = true;
        $user = User::query()->sole();

        foreach (array_slice($codes, 1) as $i => $code) {
            $update = IncomingUpdate::fromArray($this->factory->callback('k1:lg:'.$code, 501), 'homi_test_bot');
            $ctx = new BotContext($user, 'ru', UpdateFactory::FIRST_USER_ID, 501, 900 + $i, $update->callbackQueryId(), $update, app(TelegramBot::class), 9000 + $i);
            $payload = CallbackCodec::decode('k1:lg:'.$code);
            expect($payload)->not->toBeNull();
            $handler = app(LanguageCallback::class);
            expect($handler->accepts($ctx, $payload))->toBeTrue();
            $handler->handle($ctx, $payload);
        }
    });

    $this->factory->post($this->factory->callback('k1:lg:'.$codes[0], 501))->assertOk();

    $user = User::query()->sole();
    $menus = array_column(callsOf($this->api, 'setMyCommands'), 1);
    expect(count($menus))->toBeLessThanOrEqual(3)
        ->and(end($menus))->toBe(chatMenu('en'))
        ->and(app(SettingsService::class)->get($user)->locale->value)->toBe('en')
        ->and([$user->bot_commands_locale, $user->bot_commands_version])->toBe(['en', app(BotCommandList::class)->version()]);
});

it('does not record over columns another run changed during the call, and sets the menu again', function (): void {
    Event::fake([SettingsChanged::class]);
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active, 'language_code' => 'ru']);
    $changed = false;
    $this->api->during('setMyCommands', function () use (&$changed, $user): void {
        if (! $changed) {
            $changed = true;
            User::query()->whereKey($user->id)->update(['bot_commands_locale' => 'en', 'bot_commands_version' => app(BotCommandList::class)->version()]);
        }
    });

    app(LanguageSwitcher::class)->switch($user, 'uz');

    expect(array_column(callsOf($this->api, 'setMyCommands'), 1))->toBe([chatMenu('uz'), chatMenu('uz')])
        ->and($user->fresh()?->bot_commands_locale)->toBe('uz');
});

it('leaves the menu to the run that holds the lock and returns at once', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active, 'language_code' => 'ru']);
    $lock = Cache::lock('bot:commands:'.$user->id, 30);
    expect($lock->get())->toBeTrue();

    app(BotCommandList::class)->applyToChat($user, 'uz');
    $lock->release();
    app(BotCommandList::class)->applyToChat($user, 'uz');

    expect(array_column(callsOf($this->api, 'setMyCommands'), 1))->toBe([chatMenu('uz')]);
});

it('makes no call for a chat that is not active', function (BotChatState $state): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => $state]);

    app(LanguageSwitcher::class)->switch($user, 'uz');
    app(BotCommandList::class)->applyToChat($user, 'en');

    expect($this->api->calls())->toBe([])
        ->and(app(SettingsService::class)->get($user)->locale->value)->toBe('uz');
})->with([BotChatState::Never, BotChatState::Blocked]);

it('refuses a language the bot does not know', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);

    expect(fn () => app(LanguageSwitcher::class)->switch($user, 'de'))->toThrow(InvalidArgumentException::class);
});

it('syncs the menu from the queued listener when the Mini App changes the locale, once', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active, 'language_code' => 'ru']);
    Sanctum::actingAs($user, ['app:read', 'app:write']);

    $this->patchJson('/api/v1/settings', ['locale' => 'en'])->assertOk();
    $this->patchJson('/api/v1/settings', ['locale' => 'en'])->assertOk();

    expect(array_column(callsOf($this->api, 'setMyCommands'), 1))->toBe([chatMenu('en')])
        ->and($user->fresh()?->bot_commands_locale)->toBe('en');
});

it('runs the listener on the telegram queue and only for a locale change', function (): void {
    Event::fake([SettingsChanged::class]);
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active, 'language_code' => 'ru']);
    app(SettingsService::class)->patch($user, ['locale' => 'uz']);
    $listener = app(SyncBotCommandsOnLocaleChange::class);

    $listener->handle(new SettingsChanged($user->id, ['currency']));
    $none = $this->api->calls();
    $listener->handle(new SettingsChanged($user->id, ['currency', 'locale']));

    expect($listener->viaQueue())->toBe('telegram')
        ->and($listener)->toBeInstanceOf(ShouldQueue::class)
        ->and($none)->toBe([])
        ->and(array_column(callsOf($this->api, 'setMyCommands'), 1))->toBe([chatMenu('uz')]);
});

it('applies a stale list version on /start', function (): void {
    Event::fake([SettingsChanged::class]);
    User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active, 'language_code' => 'ru', 'bot_commands_locale' => 'ru', 'bot_commands_version' => 'deadbeef']);

    $this->factory->post($this->factory->command('/start'))->assertOk();
    $this->factory->post($this->factory->command('/start'))->assertOk();

    expect(array_column(callsOf($this->api, 'setMyCommands'), 1))->toBe([chatMenu('ru')])
        ->and(User::query()->sole()->bot_commands_version)->toBe(app(BotCommandList::class)->version());
});

it('applies on /start the language a user chose in the Mini App before starting the bot', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Never, 'language_code' => 'ru']);
    app(SettingsService::class)->patch($user, ['locale' => 'en']);
    $this->api = FakeBotApi::install();

    $this->factory->post($this->factory->command('/start'))->assertOk();

    expect(array_column(callsOf($this->api, 'setMyCommands'), 1))->toBe([chatMenu('en')]);
});

it('resets the chat menu and clears both columns, ignoring an error', function (bool $fails): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active, 'bot_commands_locale' => 'uz', 'bot_commands_version' => 'deadbeef']);

    if ($fails) {
        $this->api->answer('deleteMyCommands', FakeBotApi::error(400, 'Bad Request: synthetic refusal'));
    }

    app(BotCommandList::class)->resetChat($user);

    expect($this->api->calls())->toBe([['deleteMyCommands', ['scope' => ['type' => 'chat', 'chat_id' => UpdateFactory::FIRST_USER_ID]]]])
        ->and($user->fresh()?->only(['bot_commands_locale', 'bot_commands_version']))->toBe(['bot_commands_locale' => null, 'bot_commands_version' => null]);
})->with(['answered' => false, 'refused' => true]);

it('answers an unknown language or an unregistered origin with the outdated alert', function (string $data): void {
    $update = $this->factory->callback($data, 501);

    $this->factory->post($update)->assertOk();

    expect($this->api->calls()[0])->toBe(['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id'], 'text' => BotText::plain('stale.alert', [], 'ru'), 'show_alert' => true]])
        ->and(callsOf($this->api, 'setMyCommands'))->toBe([])
        ->and(User::query()->sole()->settings?->locale_chosen_at)->toBeNull();
})->with(['k1:lg:uz:s', 'k1:lg:de', 'k1:lg', 'k1:lg:uz:x:y']);
