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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/*
 * WP-52, section 4: the chat's command menu and its two columns stay the list of the user's language when two
 * language switches race (two buttons pressed in a row, or a press and the queued listener of a Mini App change).
 * `BotCommandList` decides, calls and stores under a lock of the user's row and re-reads the wanted locale inside it.
 * The first switch (to uz) gets a slow `setMyCommands`; the second (to en) starts 0.3 s later with a fast one. Without
 * the lock the second would store `en` first and the first would overwrite it with `uz` while the settings say `en`.
 * Whichever switch saves its locale last, the stored menu and the last `setMyCommands` must be of that locale.
 */
it('leaves the stored menu locale equal to the settings locale when two switches race', function (): void {
    $user = User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active, 'language_code' => 'ru']);
    $id = $user->id;
    $startAt = microtime(true) + 2.0;
    $tasks = [];

    foreach (['uz' => [0.0, 1_500_000], 'en' => [0.3, 200_000]] as $locale => [$delay, $callMicros]) {
        $tasks[] = static function () use ($id, $locale, $delay, $callMicros, $startAt): array {
            Event::fake([SettingsChanged::class]);
            $calls = [];
            $base = rtrim((string) (Config::get('telegram.http.base_url') ?: 'https://api.telegram.org'), '/');
            Http::fake([$base.'/bot*' => static function (Request $request) use (&$calls, $callMicros): PromiseInterface {
                usleep($callMicros);
                $calls[] = [$request->data()['commands'][0]['description'] ?? null, microtime(true)];

                return Http::response(['ok' => true, 'result' => true]);
            }]);
            $switcher = app(LanguageSwitcher::class);
            $subject = User::query()->findOrFail($id);
            if ($startAt + $delay > microtime(true)) {
                time_sleep_until($startAt + $delay);
            }

            $switcher->switch($subject, $locale);

            return $calls;
        };
    }

    $calls = array_merge(...concurrently($tasks));
    usort($calls, fn (array $a, array $b): int => $a[1] <=> $b[1]);
    $fresh = User::query()->findOrFail($id);
    $settingsLocale = app(SettingsService::class)->get($fresh)->locale->value;

    expect($settingsLocale)->toBeIn(['uz', 'en'])
        ->and($fresh->bot_commands_locale)->toBe($settingsLocale)
        ->and($fresh->bot_commands_version)->toBe(app(BotCommandList::class)->version())
        ->and(end($calls)[0])->toBe(app(BotCommandList::class)->for($settingsLocale)[0]['description']);
});
