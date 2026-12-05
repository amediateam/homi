<?php

use App\Enums\Identity\BotChatState;
use App\Events\Identity\SettingsChanged;
use App\Models\User;
use App\Services\Identity\SettingsService;
use App\Services\Telegram\BotCommandList;
use App\Services\Telegram\LanguageSwitcher;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/*
 * WP-52, section 4: the chat's command menu and its two columns stay the list of the user's language when two
 * language switches race (two buttons pressed in a row, or a press and the queued listener of a Mini App change). The
 * first switch (to uz) gets a slow `setMyCommands`; the second (to en) starts 0.3 s later. `BotCommandList` holds no
 * row lock and no transaction during the call: with the per-user cache lock shared (the database store here, Redis on
 * the servers) the second run returns at once and the first catches up with `en`; with the lock lost (each worker its
 * own array store, as after an expiry) the conditional record and the next round still end on the settings' locale.
 */

/**
 * @return list<Closure(): array{calls: list<array{0: string|null, 1: float, 2: int}>}>
 */
function languageRaceTasks(int $id, string $store): array
{
    $startAt = microtime(true) + 2.0;
    $tasks = [];

    foreach (['uz' => [0.0, 1_500_000], 'en' => [0.3, 200_000]] as $locale => [$delay, $callMicros]) {
        $tasks[] = static function () use ($id, $locale, $delay, $callMicros, $startAt, $store): array {
            app('cache')->setDefaultDriver($store);
            Event::fake([SettingsChanged::class]);
            $calls = [];
            $base = rtrim((string) (Config::get('telegram.http.base_url') ?: 'https://api.telegram.org'), '/');
            Http::fake([$base.'/bot*' => static function (Request $request) use (&$calls, $callMicros): PromiseInterface {
                $level = DB::transactionLevel();
                usleep($callMicros);
                $calls[] = [$request->data()['commands'][0]['description'] ?? null, microtime(true), $level];

                return Http::response(['ok' => true, 'result' => true]);
            }]);
            $switcher = app(LanguageSwitcher::class);
            $subject = User::query()->findOrFail($id);

            if ($startAt + $delay > microtime(true)) {
                time_sleep_until($startAt + $delay);
            }

            $switcher->switch($subject, $locale);

            return ['calls' => $calls];
        };
    }

    return $tasks;
}

/**
 * @param  list<array{calls: list<array{0: string|null, 1: float, 2: int}>}>  $results
 * @return list<array{0: string|null, 1: float, 2: int}> every call, in time order
 */
function languageRaceCalls(array $results): array
{
    $calls = array_merge(...array_column($results, 'calls'));
    usort($calls, fn (array $a, array $b): int => $a[1] <=> $b[1]);

    return $calls;
}

function assertMenuMatchesSettings(int $id, array $calls): void
{
    $fresh = User::query()->findOrFail($id);
    $settingsLocale = app(SettingsService::class)->get($fresh)->locale->value;

    expect($settingsLocale)->toBeIn(['uz', 'en'])
        ->and($fresh->bot_commands_locale)->toBe($settingsLocale)
        ->and($fresh->bot_commands_version)->toBe(app(BotCommandList::class)->version())
        ->and(end($calls)[0])->toBe(app(BotCommandList::class)->for($settingsLocale)[0]['description'])
        ->and(array_unique(array_column($calls, 2)))->toBe([0]);
}

it('lets the run that holds the shared lock catch up with the switch made during its call', function (): void {
    $id = User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active, 'language_code' => 'ru'])->id;

    $results = concurrently(languageRaceTasks($id, 'database'));

    $calls = languageRaceCalls($results);
    assertMenuMatchesSettings($id, $calls);
    expect($results[1]['calls'])->toBe([])
        ->and(count($results[0]['calls']))->toBeLessThanOrEqual(3);
});

it('still ends on the settings locale when the lock is not shared', function (): void {
    $id = User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active, 'language_code' => 'ru'])->id;

    assertMenuMatchesSettings($id, languageRaceCalls(concurrently(languageRaceTasks($id, 'array'))));
});
