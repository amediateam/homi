<?php

use App\Models\User;
use App\Models\UserSetting;
use App\Services\Identity\SettingsService;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-56, "Tests" row 1 (BOT-017, BOT-074, BOT-025 from the panel; BR-BOT-073 … BR-BOT-080, BR-BOT-103): `/settings`
 * sends one panel with five rows and `✅` on the stored values; every option press saves through WP-40's settings
 * service — the same record `GET /api/v1/settings` reads — answers `Сохранил ✅` and re-renders the pressed message;
 * the language row switches through WP-52 and re-renders in the new language; a header press is silent; a value
 * outside the current option list is an outdated button. Service news is bot-only: `GET` and `PATCH /api/v1/settings`
 * neither show nor accept it (decision L7). The exact texts and keyboards are the transcript `settings.json`'s.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot']);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** Posts `/settings` and answers the id of the panel the bot sent. */
function settingsPanelOpen(UpdateFactory $factory, FakeBotApi $api): int
{
    $factory->post($factory->command('/settings'))->assertOk();
    $last = array_key_last($api->calls());

    return (int) $api->result((int) $last)['message_id'];
}

/** Presses a button with these data on the panel. */
function settingsPanelPress(UpdateFactory $factory, string $data, int $messageId): void
{
    $factory->post($factory->callback($data, $messageId))->assertOk();
}

/** The bot's user of the conversation (`A`). */
function settingsPanelUser(): User
{
    return User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID)->sole();
}

/**
 * The callback data of the ticked buttons of the last panel the bot sent or edited.
 *
 * @return list<string>
 */
function settingsPanelTicks(FakeBotApi $api): array
{
    $panels = array_values(array_filter($api->calls(), fn (array $call): bool => in_array($call[0], ['sendMessage', 'editMessageText'], true)));
    $rows = end($panels)[1]['reply_markup']['inline_keyboard'] ?? [];
    $ticked = [];

    foreach ($rows as $row) {
        foreach ($row as $button) {
            if (str_starts_with((string) $button['text'], InlineKeyboard::SELECTED)) {
                $ticked[] = (string) $button['callback_data'];
            }
        }
    }

    return $ticked;
}

/** The text of the last panel the bot sent or edited. */
function settingsPanelText(FakeBotApi $api): string
{
    $panels = array_values(array_filter($api->calls(), fn (array $call): bool => in_array($call[0], ['sendMessage', 'editMessageText'], true)));

    return (string) end($panels)[1]['text'];
}

it('sends the panel as a new message with five rows, each with its header, and ticks the stored values', function (): void {
    settingsPanelOpen($this->factory, $this->api);
    app(SettingsService::class)->patch(settingsPanelUser(), ['quiet_hours' => ['from' => 0, 'to' => 9], 'digest_hours' => [19], 'currency' => 'UZS', 'service_news' => false]);

    settingsPanelOpen($this->factory, $this->api);

    $calls = $this->api->calls();
    $panel = end($calls);
    $headers = array_values(array_filter(array_merge(...$panel[1]['reply_markup']['inline_keyboard']), fn (array $button): bool => $button['callback_data'] === 'k1:nop'));

    expect(array_column($calls, 0))->toBe(['sendMessage', 'sendMessage'])
        ->and(array_column($headers, 'text'))->toBe(array_map(fn (string $row): string => BotText::plain('settings.headers.'.$row), ['quiet', 'digest', 'language', 'currency', 'news']))
        ->and(settingsPanelTicks($this->api))->toBe(['k1:st:q:3', 'k1:st:d:3', 'k1:lg:ru:s', 'k1:st:c:UZS', 'k1:st:n:0'])
        ->and(settingsPanelText($this->api))->toContain('00:00–09:00')->toContain('19:00')->toContain(BotText::get('settings.currency.uzs'))->toContain(BotText::get('settings.news.off'));
    $this->api->assertNoViolations();
});

it('shows a new user the defaults and service news on', function (): void {
    settingsPanelOpen($this->factory, $this->api);

    expect(settingsPanelTicks($this->api))->toBe(['k1:st:q:2', 'k1:st:d:0', 'k1:lg:ru:s', 'k1:st:c:USD', 'k1:st:n:1']);
});

it('saves each option with the toast and re-renders the pressed message, the record and the API agreeing', function (string $data, string $path, mixed $value): void {
    $panel = settingsPanelOpen($this->factory, $this->api);
    $before = count($this->api->calls());

    settingsPanelPress($this->factory, $data, $panel);

    $after = array_slice($this->api->calls(), $before);
    expect(array_column($after, 0))->toBe(['answerCallbackQuery', 'editMessageText'])
        ->and($after[0][1]['text'] ?? null)->toBe(BotText::plain('toasts.saved'))
        ->and($after[1][1]['message_id'])->toBe($panel)
        ->and(settingsPanelTicks($this->api))->toContain($data);

    Sanctum::actingAs(settingsPanelUser(), ['app:read']);
    $this->getJson('/api/v1/settings')->assertOk()->assertJsonPath($path, $value);
})->with([
    '23:00–08:00' => ['k1:st:q:2', 'data.quiet_hours', ['from' => 23, 'to' => 8]],
    'выкл' => ['k1:st:q:0', 'data.quiet_hours', null],
    '12:00 и 20:00' => ['k1:st:d:2', 'data.digest_hours', [12, 20]],
    'Сумы' => ['k1:st:c:UZS', 'data.currency', 'UZS'],
]);

it('stores Не присылать as service news off, which the API neither shows nor changes', function (): void {
    settingsPanelPress($this->factory, 'k1:st:n:0', settingsPanelOpen($this->factory, $this->api));
    $user = settingsPanelUser();

    expect(UserSetting::query()->whereKey($user->id)->sole()->service_news)->toBeFalse()
        ->and(settingsPanelTicks($this->api))->toContain('k1:st:n:0');

    Sanctum::actingAs($user, ['app:read']);
    $this->getJson('/api/v1/settings')->assertOk()->assertJsonMissingPath('data.service_news');
});

it('answers the toast again for the current option, and does not log Telegram\'s "not modified" as an error', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->level.' '.$event->message;
    });
    $panel = settingsPanelOpen($this->factory, $this->api);
    settingsPanelPress($this->factory, 'k1:st:q:2', $panel);
    $before = count($this->api->calls());
    $this->api->answer('editMessageText', FakeBotApi::notModified());

    settingsPanelPress($this->factory, 'k1:st:q:2', $panel);

    $after = array_slice($this->api->calls(), $before);
    expect(array_column($after, 0))->toBe(['answerCallbackQuery', 'editMessageText'])
        ->and($after[0][1]['text'] ?? null)->toBe(BotText::plain('toasts.saved'))
        ->and(array_filter($logged, fn (string $line): bool => preg_match('/^(error|critical|alert|emergency|warning) /', $line) === 1))->toBe([]);
    $this->api->assertNoViolations();
});

it('switches to English from the language row: the panel and the toast in English, one setMyCommands for the chat', function (): void {
    $panel = settingsPanelOpen($this->factory, $this->api);
    $before = count($this->api->calls());

    settingsPanelPress($this->factory, 'k1:lg:en:s', $panel);

    $after = array_slice($this->api->calls(), $before);
    expect(array_column($after, 0))->toBe(['setMyCommands', 'answerCallbackQuery', 'editMessageText'])
        ->and($after[0][1]['scope'])->toBe(['type' => 'chat', 'chat_id' => UpdateFactory::FIRST_USER_ID])
        ->and($after[1][1]['text'] ?? null)->toBe('Saved ✅')
        ->and($after[2][1]['message_id'])->toBe($panel)
        ->and($after[2][1]['text'])->toContain(BotText::get('settings.panel.title', [], 'en'))->toContain(BotText::get('buttons.lang_en', [], 'en'))
        ->and(settingsPanelTicks($this->api))->toContain('k1:lg:en:s')
        ->and(app(SettingsService::class)->get(settingsPanelUser())->locale->value)->toBe('en');
});

it('answers a header press silently and edits nothing', function (): void {
    $panel = settingsPanelOpen($this->factory, $this->api);
    $before = count($this->api->calls());

    settingsPanelPress($this->factory, 'k1:nop', $panel);

    $after = array_slice($this->api->calls(), $before);
    expect(array_column($after, 0))->toBe(['answerCallbackQuery'])
        ->and(array_keys($after[0][1]))->toBe(['callback_query_id']);
});

it('renders the Uzbek panel with the fixed copy: oʻch. with one dot, one quiet-hours term, soʻm', function (): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'uz');
    $panel = settingsPanelOpen($factory, $this->api);
    settingsPanelPress($factory, 'k1:st:q:0', $panel);
    settingsPanelPress($factory, 'k1:st:c:UZS', $panel);

    $text = settingsPanelText($this->api);
    $calls = $this->api->calls();
    $labels = array_column(array_merge(...end($calls)[1]['reply_markup']['inline_keyboard']), 'text');

    expect($text)->toContain('🌙 Sokin soatlar: oʻch. Bu vaqtda')->not->toContain('oʻch..')->not->toContain('Sokinlik')
        ->and($text)->toContain('💱 Valyuta: Soʻm')
        ->and($labels)->toContain('✅ oʻch.', '🌙 Sokin soatlar', '✅ Soʻm');
});

it('refuses a forged or outdated value with the outdated alert and saves nothing', function (string $data): void {
    $panel = settingsPanelOpen($this->factory, $this->api);
    $user = settingsPanelUser();
    $stored = UserSetting::query()->whereKey($user->id)->sole()->getAttributes();
    $before = count($this->api->calls());

    settingsPanelPress($this->factory, $data, $panel);

    $after = array_slice($this->api->calls(), $before);
    expect($after[0][0])->toBe('answerCallbackQuery')
        ->and($after[0][1]['show_alert'] ?? false)->toBeTrue()
        ->and($after[0][1]['text'])->toBe(BotText::plain('stale.alert'))
        ->and(array_column($after, 0))->not->toContain('editMessageText')
        ->and(UserSetting::query()->whereKey($user->id)->sole()->getAttributes())->toBe($stored);
})->with(['k1:st:q:5', 'k1:st:q:01', 'k1:st:d:4', 'k1:st:c:EUR', 'k1:st:c:usd', 'k1:st:n:2', 'k1:st:n:true', 'k1:st:x:1', 'k1:st:q', 'k1:st:q:1:2', 'k1:nop:1']);

it('takes a value out of the option list as outdated once the list no longer has it', function (): void {
    $panel = settingsPanelOpen($this->factory, $this->api);
    config(['settings.quiet_hours' => [null, [22, 8]]]);
    $before = count($this->api->calls());

    settingsPanelPress($this->factory, 'k1:st:q:2', $panel);

    expect(array_slice($this->api->calls(), $before)[0][1]['show_alert'] ?? false)->toBeTrue()
        ->and(UserSetting::query()->whereKey(settingsPanelUser()->id)->value('quiet_start'))->toBe('23:00:00');
});

it('shows a change made through the API in the next panel', function (): void {
    settingsPanelOpen($this->factory, $this->api);
    Sanctum::actingAs(settingsPanelUser(), ['app:read', 'app:write']);
    $this->patchJson('/api/v1/settings', ['currency' => 'UZS', 'digest_hours' => [9, 19]])->assertOk();

    settingsPanelOpen($this->factory, $this->api);

    expect(settingsPanelTicks($this->api))->toContain('k1:st:c:UZS', 'k1:st:d:1')
        ->and(settingsPanelText($this->api))->toContain('09:00, 19:00');
});

it('shows a stored value outside the option list as text and ticks no option of its row', function (): void {
    settingsPanelOpen($this->factory, $this->api);
    UserSetting::query()->whereKey(settingsPanelUser()->id)->update(['quiet_start' => '21:00:00', 'quiet_end' => '07:00:00', 'digest_hours' => '[8]']);

    settingsPanelOpen($this->factory, $this->api);

    $ticks = settingsPanelTicks($this->api);
    expect(settingsPanelText($this->api))->toContain('21:00–07:00')->toContain('📬 Подборки: 08:00')
        ->and($ticks)->toBe(['k1:lg:ru:s', 'k1:st:c:USD', 'k1:st:n:1']);
});

it('leaves service news out of PATCH /api/v1/settings: the key is ignored, the record unchanged, the answer without it', function (): void {
    settingsPanelOpen($this->factory, $this->api);
    $user = settingsPanelUser();
    Sanctum::actingAs($user, ['app:read', 'app:write']);

    $this->patchJson('/api/v1/settings', ['service_news' => false])->assertOk()->assertJsonMissingPath('data.service_news');
    $this->patchJson('/api/v1/settings', ['service_news' => false, 'currency' => 'UZS'])->assertOk()->assertJsonMissingPath('data.service_news');

    $row = UserSetting::query()->whereKey($user->id)->sole();
    expect($row->service_news)->toBeTrue()
        ->and($row->currency->value)->toBe('UZS');
});

it('does not show service news in GET /api/v1/settings, whatever its value', function (bool $news): void {
    settingsPanelOpen($this->factory, $this->api);
    $user = settingsPanelUser();
    app(SettingsService::class)->patch($user, ['service_news' => $news]);
    Sanctum::actingAs($user, ['app:read']);

    $body = $this->getJson('/api/v1/settings')->assertOk()->json('data');

    expect($body)->not->toHaveKey('service_news')
        ->and((string) json_encode($body))->not->toContain('news');
})->with(['on' => true, 'off' => false]);

it('answers /settings and its buttons while radars are switched off: none of them is a radar entry', function (): void {
    config(['radar.creation_enabled' => false]);

    $panel = settingsPanelOpen($this->factory, $this->api);
    settingsPanelPress($this->factory, 'k1:st:c:UZS', $panel);
    settingsPanelPress($this->factory, 'k1:nop', $panel);

    expect($this->api->methods())->toBe(['sendMessage', 'answerCallbackQuery', 'editMessageText', 'answerCallbackQuery'])
        ->and(UserSetting::query()->whereKey(settingsPanelUser()->id)->sole()->currency->value)->toBe('UZS');
});

it('keeps two panels in the chat working on the server state, re-rendering only the pressed one', function (): void {
    $first = settingsPanelOpen($this->factory, $this->api);
    $second = settingsPanelOpen($this->factory, $this->api);
    settingsPanelPress($this->factory, 'k1:st:n:0', $second);
    $before = count($this->api->calls());

    settingsPanelPress($this->factory, 'k1:st:c:UZS', $first);

    $after = array_slice($this->api->calls(), $before);
    expect(array_column($after, 0))->toBe(['answerCallbackQuery', 'editMessageText'])
        ->and($after[1][1]['message_id'])->toBe($first)
        ->and(settingsPanelTicks($this->api))->toContain('k1:st:c:UZS', 'k1:st:n:0');
});

it('lays the keyboard out with option rows only while dev035 is on')->todo('DEV-035 (LB-BOT-026) is not approved; bot.dev035 stays off');

it('keeps every setting named in the panel text while dev035 is on')->todo('DEV-035 (LB-BOT-026) is not approved; bot.dev035 stays off');
