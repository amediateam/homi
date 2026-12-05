<?php

/*
 * WP-51, "Arch — TelegramArchTest", part 1: under `App\Telegram` only `App\Telegram\Rendering` escapes, formats numbers,
 * strips tags or translates — so every text a user sees goes through `BotText`, `Html` and `BotFormat` — and only
 * `App\Telegram\Client` talks HTTP, so every Bot API call goes through the one client of WP-50 (its token handling,
 * retries and metrics). Only `App\Telegram\Rendering` marks a text as trusted HTML (`new HtmlString`, `Html::raw()`), so
 * every other string a handler sends is escaped by the responder. Part 2: the reply keyboard (`request_contact`) is used
 * only by the classes of the allow-list — the `/owner` handlers of WP-56 under `App\Telegram\Handlers\Owner`; every
 * other button of the bot is inline.
 */

arch('formats and translates only in App\Telegram\Rendering')
    ->expect('App\Telegram')
    ->not->toUse([
        'htmlspecialchars', 'html_entity_decode', 'e', 'number_format', 'strip_tags', '__', 'trans', 'trans_choice',
        'Illuminate\Support\Facades\Lang', 'Illuminate\Support\Number', 'NumberFormatter', 'Illuminate\Translation', 'Illuminate\Contracts\Translation',
    ])
    ->ignoring('App\Telegram\Rendering');

// A file scan rather than `toOnlyBeUsedIn()`, which parses every class Composer knows and costs about 120 MB in CI's
// single test process (512 MB); `ignoring()` would drop the keyboard as a dependency too.
it('uses the reply keyboard only in the /owner handlers', function (): void {
    $root = dirname(__DIR__, 2).'/app';
    $allowed = [$root.'/Telegram/Keyboards/ReplyKeyboard.php', $root.'/Telegram/Handlers/Owner/'];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $found = [];

    foreach ($files as $file) {
        $path = $file->getPathname();

        if (str_ends_with($path, '.php') && ! collect($allowed)->contains(fn (string $prefix): bool => str_starts_with($path, $prefix))
            && preg_match('/\bReplyKeyboard\b/', (string) file_get_contents($path)) === 1) {
            $found[] = substr($path, strlen($root) + 1);
        }
    }

    expect($found)->toBe([]);
});

// A file scan as well (no class graph): a trusted HTML string is made only where the catalogue texts are rendered.
it('makes trusted HTML only in App\Telegram\Rendering', function (): void {
    $root = dirname(__DIR__, 2).'/app/Telegram';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $found = [];

    foreach ($files as $file) {
        $path = $file->getPathname();

        if (str_ends_with($path, '.php') && ! str_starts_with($path, $root.'/Rendering/')
            && preg_match('/\bnew\s+[\\\\A-Za-z]*HtmlString\b|\bHtml::raw\s*\(/', (string) file_get_contents($path)) === 1) {
            $found[] = substr($path, strlen($root) + 1);
        }
    }

    expect($found)->toBe([]);
});

arch('talks HTTP only in App\Telegram\Client')
    ->expect('App\Telegram')
    ->not->toUse(['Illuminate\Support\Facades\Http', 'Illuminate\Http\Client', 'GuzzleHttp', 'curl_init', 'file_get_contents', 'fsockopen'])
    ->ignoring('App\Telegram\Client');

it('resolves no translator outside App\Telegram\Rendering', function (): void {
    $root = dirname(__DIR__, 2).'/app/Telegram';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $found = [];

    foreach ($files as $file) {
        $path = $file->getPathname();

        if (str_ends_with($path, '.php') && ! str_starts_with($path, $root.'/Rendering/')
            && preg_match('/\b(?:app|resolve|make)\(\s*[\'"](?:translator|Illuminate\\\\Translation)/i', (string) file_get_contents($path)) === 1) {
            $found[] = substr($path, strlen($root) + 1);
        }
    }

    expect($found)->toBe([]);
});
