<?php

use App\Services\Telegram\BotCommandList;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Profile\BotProfile;
use App\Telegram\Rendering\BotText;
use Carbon\CarbonInterval;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\Support\Telegram\FakeBotApi;

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
});

function profileWrites(FakeBotApi $api): array
{
    return array_values(array_filter($api->calls(), fn (array $call): bool => str_starts_with($call[0], 'set')));
}

it('sets the localized profile and settings once, then detects no drift', function (): void {
    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();

    $this->api->assertSent('setMySettings', ['supports_inline_queries' => false, 'can_join_groups' => false]);
    $this->api->assertSent('setChatMenuButton', ['menu_button' => [
        'type' => 'web_app', 'text' => BotText::plain('profile.menu_button'), 'web_app' => ['url' => 'https://app.homi.test/'],
    ]]);

    foreach (['', 'ru', 'uz', 'en'] as $language) {
        $locale = $language ?: 'ru';
        $languageParams = $language === '' ? [] : ['language_code' => $language];
        $this->api->assertSent('setMyName', $languageParams + ['name' => BotText::plain('profile.name', [], $locale)]);
        $this->api->assertSent('setMyDescription', $languageParams + ['description' => BotText::plain('profile.description')]);
        $this->api->assertSent('setMyShortDescription', $languageParams + ['short_description' => BotText::plain('profile.short_description', [], $locale)]);
        $this->api->assertSent('setMyCommands', $languageParams + [
            'scope' => ['type' => 'default'], 'commands' => app(BotCommandList::class)->for($locale),
        ]);
    }

    $writes = profileWrites($this->api);
    expect($writes)->toHaveCount(18);
    Sleep::assertSleptTimes(17);
    Sleep::assertSlept(fn (CarbonInterval $period): bool => $period->totalSeconds >= 1, 17);

    $this->artisan('telegram:profile', ['operation' => 'diff'])
        ->expectsOutputToContain('No changes')
        ->expectsOutputToContain('Main Mini App')
        ->expectsOutputToContain('Privacy policy')
        ->assertSuccessful();
    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();

    expect(profileWrites($this->api))->toBe($writes);
    $this->api->assertNoViolations();
});

it('reports drift without writing, then repairs just the Russian and missing Uzbek menus', function (): void {
    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();
    $bot = app(TelegramBot::class);
    $bot->setMyCommands(['language_code' => 'ru', 'commands' => [['command' => 'old', 'description' => 'Old']]]);
    $bot->setMyCommands(['language_code' => 'uz', 'commands' => []]);
    $before = count(profileWrites($this->api));

    $this->artisan('telegram:profile', ['operation' => 'diff'])
        ->expectsOutputToContain('setMyCommands (ru)')
        ->expectsOutputToContain('setMyCommands (uz)')
        ->assertFailed();
    expect(profileWrites($this->api))->toHaveCount($before);

    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();
    $changes = array_slice(profileWrites($this->api), $before);
    expect(array_column($changes, 0))->toBe(['setMyCommands', 'setMyCommands'])
        ->and(array_column(array_column($changes, 1), 'language_code'))->toBe(['ru', 'uz']);
});

it('requires both approvals in protected environments before any call', function (string $environment, bool $enabled, bool $approved, bool $allowed): void {
    app()->instance('env', $environment);
    config(['telegram.profile_sync_allowed' => $enabled]);

    $this->artisan('telegram:profile', ['operation' => 'sync', '--approved' => $approved, '--by' => 'release-operator'])
        ->assertExitCode($allowed ? 0 : 1);

    if ($allowed) {
        $this->api->assertSent('setMySettings');
    } else {
        $this->api->assertNothingSent();
    }
})->with([
    ['staging', false, true, false],
    ['staging', true, false, false],
    ['staging', true, true, true],
    ['production', false, true, false],
    ['production', true, false, false],
    ['production', true, true, true],
    ['prod', true, false, false],
    ['prod', false, true, false],
    ['prod', true, true, true],
    ['', false, false, false],
]);

it('requires an operator outside local and testing before making a call', function (string $by): void {
    app()->instance('env', 'staging');
    config(['telegram.profile_sync_allowed' => true]);

    $this->artisan('telegram:profile', ['operation' => 'sync', '--approved' => true, '--by' => $by])
        ->expectsOutputToContain('--by')
        ->assertFailed();

    $this->api->assertNothingSent();
})->with(['', '   ']);

it('audits one sync with only the applied setting names and the operator', function (bool $partial): void {
    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();
    $bot = app(TelegramBot::class);
    $bot->setMyName(['name' => 'An old name']);
    $bot->setMyDescription(['description' => 'An old description']);
    if ($partial) {
        $this->api->answer('setMyDescription', FakeBotApi::serverError());
    }
    Log::spy();
    app()->instance('env', 'staging');
    config(['telegram.profile_sync_allowed' => true]);

    $this->artisan('telegram:profile', ['operation' => 'sync', '--approved' => true, '--by' => 'release-operator'])
        ->assertExitCode($partial ? 1 : 0);

    Log::shouldHaveReceived('info')->with('telegram.profile.synced', [
        'username' => 'homi_test_bot',
        'by' => 'release-operator',
        'environment' => 'staging',
        'settings' => $partial ? ['setMyName (default)'] : ['setMyName (default)', 'setMyDescription (default)'],
        'partial' => $partial,
    ])->once();
})->with([false, true]);

it('logs a sync that fails on its first write, naming the setting and not its value', function (): void {
    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();
    app(TelegramBot::class)->setMyName(['name' => 'An old name']);
    $this->api->answer('setMyName', FakeBotApi::serverError());
    Log::spy();
    app()->instance('env', 'staging');
    config(['telegram.profile_sync_allowed' => true]);

    $this->artisan('telegram:profile', ['operation' => 'sync', '--approved' => true, '--by' => 'release-operator'])
        ->assertFailed();

    Log::shouldHaveReceived('warning')->with('telegram.profile.sync_failed', [
        'username' => 'homi_test_bot',
        'by' => 'release-operator',
        'environment' => 'staging',
        'failed' => 'setMyName (default)',
    ])->once();
    Log::shouldNotHaveReceived('info', ['telegram.profile.synced', Mockery::any()]);
});

it('takes only a short operator handle as --by', function (string $by): void {
    app()->instance('env', 'staging');
    config(['telegram.profile_sync_allowed' => true]);

    $this->artisan('telegram:profile', ['operation' => 'sync', '--approved' => true, '--by' => $by])
        ->expectsOutputToContain('--by takes a short operator handle')
        ->assertExitCode(2);

    $this->api->assertNothingSent();
})->with(['two words', "line\nbreak", 'a'.str_repeat('b', 64), 'tok:en/x']);

it('audits a local sync with no drift', function (): void {
    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();
    Log::spy();

    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();

    Log::shouldHaveReceived('info')->with('telegram.profile.synced', [
        'username' => 'homi_test_bot', 'by' => null, 'environment' => 'testing', 'settings' => [], 'partial' => false,
    ])->once();
});

it('refuses the actual protected username locally, even with both approvals', function (): void {
    app()->instance('env', 'local');
    config(['telegram.profile_sync_allowed' => true, 'telegram.profile_protected_usernames' => ['@Synthetic_Production_Bot']]);
    $this->api->answer('getMe', FakeBotApi::ok([
        'username' => 'synthetic_production_bot', 'supports_inline_queries' => true, 'can_join_groups' => true,
    ]));

    $this->artisan('telegram:profile', ['operation' => 'sync', '--approved' => true])->assertFailed();

    expect($this->api->methods())->toBe(['getMe']);
});

it('validates all text limits before making calls', function (string $key, string $setting, int $limit): void {
    Lang::get('bot.profile.name', [], 'ru');
    Lang::addLines([$key => str_repeat('я', $limit)], 'ru');
    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();

    $calls = $this->api->calls();
    Lang::addLines([$key => str_repeat('я', $limit + 1)], 'ru');
    $this->artisan('telegram:profile', ['operation' => 'sync'])->expectsOutputToContain($setting)->assertFailed();

    expect($this->api->calls())->toBe($calls);
})->with([
    ['bot.profile.name', 'name (default)', 64],
    ['bot.profile.description', 'description (default)', 512],
    ['bot.profile.short_description', 'short_description (default)', 120],
    ['bot.commands.start', 'commands (default)', 256],
]);

it('validates the command count and both ends of the name and description limits', function (array $commands, bool $valid): void {
    $profile = new BotProfile(
        ['' => ['name' => '', 'description' => '', 'short_description' => '', 'commands' => $commands]],
        ['type' => 'default'],
        ['supports_inline_queries' => false, 'can_join_groups' => false],
    );

    if ($valid) {
        $profile->validate();
    } else {
        expect($profile->validate(...))->toThrow(InvalidArgumentException::class, 'commands (default)');
    }
    $this->api->assertNothingSent();
})->with([
    'single characters' => [[['command' => 'a', 'description' => 'я']], true],
    'longest name' => [[['command' => str_repeat('a', 32), 'description' => 'x']], true],
    'name too long' => [[['command' => str_repeat('a', 33), 'description' => 'x']], false],
    'empty name' => [[['command' => '', 'description' => 'x']], false],
    'capital letter' => [[['command' => 'A', 'description' => 'x']], false],
    'empty description' => [[['command' => 'a', 'description' => '']], false],
    '100 commands' => [array_map(fn (int $i): array => ['command' => 'cmd_'.$i, 'description' => 'x'], range(1, 100)), true],
    '101 commands' => [array_map(fn (int $i): array => ['command' => 'cmd_'.$i, 'description' => 'x'], range(1, 101)), false],
]);

it('requires support outside local and testing and warns when syncing locally', function (string $environment, string $operation): void {
    app()->instance('env', $environment);
    config(['telegram.support.username' => '', 'telegram.profile_sync_allowed' => true]);
    $args = $operation === 'sync' ? ['--approved' => true, '--by' => 'operator'] : [];
    $local = in_array($environment, ['local', 'testing'], true);

    $command = $this->artisan('telegram:profile', ['operation' => $operation, ...$args])
        ->expectsOutputToContain('TELEGRAM_SUPPORT_USERNAME');
    $command->assertExitCode($local && $operation === 'sync' ? 0 : 1)->run();

    if ($local) {
        $this->api->assertSent('getMe');
    } else {
        $this->api->assertNothingSent();
    }
})->with(['local', 'testing', 'staging', 'prod'])->with(['diff', 'sync']);

it('requires a valid Mini App address before comparing or setting the profile', function (string $operation, ?string $url): void {
    Log::spy();
    config(['brand.miniapp_url' => $url]);

    $this->artisan('telegram:profile', ['operation' => $operation])
        ->expectsOutputToContain('Mini App address')
        ->assertFailed();

    $this->api->assertNothingSent();
})->with([['diff'], ['sync']])->with([[null], ['http://app.homi.test/']]);

it('keeps ping out of every language menu when DEV-036 is on', function (): void {
    config(['bot.dev036' => true]);

    $this->artisan('telegram:profile', ['operation' => 'sync'])->assertSuccessful();

    $commands = array_column(array_column(array_values(array_filter(profileWrites($this->api), fn (array $call): bool => $call[0] === 'setMyCommands')), 1), 'commands');
    expect($commands)->toHaveCount(4);

    foreach ($commands as $menu) {
        expect(array_column($menu, 'command'))->toBe(['start', 'app', 'new', 'subs', 'fav', 'settings', 'owner', 'help', 'privacy']);
    }
});

it('dumps only profile data without the bot token', function (): void {
    $dir = sys_get_temp_dir().'/homi-profile-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($dir.'/app');
    app()->useStoragePath($dir);
    config(['brand.miniapp_url' => null]);
    $token = (string) config('telegram.bot.token');
    $this->api->answer('getMyDescription', FakeBotApi::ok(['description' => $token, 'other' => $token]));
    $this->freezeTime();

    try {
        $this->artisan('telegram:profile', ['operation' => 'dump'])->assertSuccessful();
        $json = File::get($dir.'/app/telegram-profile-homi_test_bot-'.now()->toDateString().'.json');
        expect($json)->not->toContain($token);
        expect(json_decode($json, true, flags: JSON_THROW_ON_ERROR))
            ->toHaveKeys(['languages', 'menu_button', 'supports_inline_queries', 'can_join_groups']);
        expect(profileWrites($this->api))->toBe([]);
    } finally {
        File::deleteDirectory($dir);
    }
});
