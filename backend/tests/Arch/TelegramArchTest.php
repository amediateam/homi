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

// File scans rather than `toOnlyBeUsedIn()`, which parses every class Composer knows and costs about 120 MB in CI's
// single test process (512 MB); `ignoring()` would drop the keyboard as a dependency too. Each scan reads the PHP
// tokens (`token_get_all`), so a comment or a text naming a class is not a use, and resolves the file's namespace and
// `use` aliases, so an alias or a qualified name is one. A file without any of the scan's words is not tokenized.
it('uses the reply keyboard and request_contact only in the /owner handlers', function (): void {
    $root = dirname(__DIR__, 2).'/app';
    $allowed = [$root.'/Telegram/Keyboards/ReplyKeyboard.php', $root.'/Telegram/Handlers/Owner/'];
    $found = [];

    foreach (telegramArchPhpFiles($root) as $path) {
        if (! collect($allowed)->contains(fn (string $prefix): bool => str_starts_with($path, $prefix))
            && telegramArchReplyKeyboardUses((string) file_get_contents($path)) !== []) {
            $found[] = substr($path, strlen($root) + 1);
        }
    }

    expect($found)->toBe([]);
});

// A trusted HTML string is made only where the catalogue texts are rendered. The reply types and the responder carry
// the type `HtmlString` (a parameter, `instanceof`), so those four files may name it; nothing outside
// `App\Telegram\Rendering` may make one.
it('makes trusted HTML only in App\Telegram\Rendering', function (): void {
    $root = dirname(__DIR__, 2).'/app/Telegram';
    $typed = array_map(fn (string $name): string => $root.'/Replies/'.$name.'.php', ['EditMessage', 'Responder', 'SendMediaGroup', 'SendMessage']);
    $found = [];

    foreach (telegramArchPhpFiles($root) as $path) {
        if (! str_starts_with($path, $root.'/Rendering/')
            && telegramArchTrustedHtmlUses((string) file_get_contents($path), in_array($path, $typed, true)) !== []) {
            $found[] = substr($path, strlen($root) + 1);
        }
    }

    expect($found)->toBe([]);
});

it('finds every form of the reply keyboard and request_contact, and none in a comment', function (string $source, array $expected): void {
    expect(telegramArchReplyKeyboardUses("<?php\nnamespace App\\Telegram\\Handlers;\n".$source))->toBe($expected);
})->with([
    'fully qualified' => ['\App\Telegram\Keyboards\ReplyKeyboard::remove();', ['name']],
    'import' => ['use App\Telegram\Keyboards\ReplyKeyboard;', ['name']],
    'import with an alias' => ["use App\\Telegram\\Keyboards\\ReplyKeyboard as RK;\nRK::remove();", ['name', 'name']],
    'group import' => ["use App\\Telegram\\Keyboards\\{ReplyKeyboard as RK};\nRK::remove();", ['name', 'name']],
    'namespace alias' => ["use App\\Telegram\\Keyboards as K;\nK\\ReplyKeyboard::remove();", ['name']],
    'relative to the namespace' => ["namespace App\\Telegram\\Keyboards;\nReplyKeyboard::remove();", ['name']],
    'class constant' => ['app(\App\Telegram\Keyboards\ReplyKeyboard::class);', ['name']],
    'class name as a text' => ["app('App\\\\Telegram\\\\Keyboards\\\\ReplyKeyboard');", ['text']],
    'request_contact in a text' => ["\$button = ['request_contact' => true];", ['text']],
    'request_contact in a heredoc' => ["\$x = <<<JSON\n{\"request_contact\": true}\nJSON;", ['text']],
    'comments only' => ["// ReplyKeyboard, request_contact\n/** @see \\App\\Telegram\\Keyboards\\ReplyKeyboard request_contact */\n# ReplyKeyboard::remove()", []],
    'a closure use and a trait use are not imports' => ["trait T {}\nfinal class C { use T; public function f(): void { \$k = 1; \$g = function () use (\$k) {}; } }", []],
]);

it('finds every way of making trusted HTML, and none in a comment', function (string $source, bool $typed, array $expected): void {
    expect(telegramArchTrustedHtmlUses("<?php\nnamespace App\\Telegram\\Handlers;\n".$source, $typed))->toBe($expected);
})->with([
    'new, fully qualified' => ["new \\Illuminate\\Support\\HtmlString('<b>x</b>');", false, ['new']],
    'new through an import' => ["use Illuminate\\Support\\HtmlString;\nnew HtmlString('x');", false, ['name', 'new']],
    'new through an alias, in a typed file' => ["use Illuminate\\Support\\HtmlString as Trusted;\nnew Trusted('x');", true, ['new']],
    'new through a namespace alias, in a typed file' => ["use Illuminate\\Support as S;\nnew S\\HtmlString('x');", true, ['new']],
    'new of the class constant' => ["new (\\Illuminate\\Support\\HtmlString::class)('x');", true, ['class']],
    'the container' => ["app(\\Illuminate\\Support\\HtmlString::class, ['html' => 'x']);", true, ['class']],
    'the class name as a text' => ["app('Illuminate\\\\Support\\\\HtmlString', ['html' => 'x']);", true, ['text']],
    'toHtmlString' => ["str('x')->toHtmlString();", false, ['toHtmlString']],
    'Html::raw' => ["use App\\Telegram\\Rendering\\Html;\nHtml::raw('x');", false, ['raw']],
    'Html::raw in another case' => ["use App\\Telegram\\Rendering\\Html;\nhtml::RAW('x');", false, ['raw']],
    'raw through an alias' => ["use App\\Telegram\\Rendering\\Html as H;\nH::raw('x');", false, ['raw']],
    'raw through a namespace alias' => ["use App\\Telegram\\Rendering as R;\nR\\Html::raw('x');", false, ['raw']],
    'raw fully qualified' => ["\\App\\Telegram\\Rendering\\Html::raw('x');", false, ['raw']],
    'the type only, in a typed file' => ["use Illuminate\\Support\\HtmlString;\nfunction f(string|HtmlString \$t): bool { return \$t instanceof HtmlString; }", true, []],
    'another raw' => ["use App\\Telegram\\Rendering\\Html;\nOther::raw('x'); Html::bold('x');", false, []],
    'comments only' => ["// new HtmlString('x'), Html::raw('x')\n/** @var \\Illuminate\\Support\\HtmlString \$x toHtmlString() */\n# H::raw()", false, []],
]);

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

/** @return list<string> the PHP files under the folder */
function telegramArchPhpFiles(string $root): array
{
    $paths = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_ends_with($file->getPathname(), '.php')) {
            $paths[] = $file->getPathname();
        }
    }

    return $paths;
}

/**
 * The code tokens of a source (no whitespace, comment or doc block), each with its class name resolved: `[kind, text,
 * resolved]`, where `resolved` is the lower-case fully qualified name a name token refers to under the file's
 * namespace and `use` aliases, and `kind` is `import` for a name inside a `use` statement at file or namespace level.
 *
 * @return list<array{0: int|string, 1: string, 2: string|null, 3: bool}>
 */
function telegramArchTokens(string $source): array
{
    $names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    $code = [];

    foreach (token_get_all($source) as $token) {
        $id = is_array($token) ? $token[0] : $token;

        if (! in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
            $code[] = [$id, is_array($token) ? $token[1] : $token];
        }
    }

    $namespace = '';
    $aliases = [];
    $depth = 0;
    $namespaceDepth = 0;
    $out = [];
    $count = count($code);

    for ($i = 0; $i < $count; $i++) {
        [$id, $text] = $code[$i];

        if ($id === T_NAMESPACE && in_array($code[$i + 1][0] ?? null, [T_STRING, T_NAME_QUALIFIED], true)) {
            $namespace = strtolower($code[$i + 1][1]);
            $aliases = [];
            $namespaceDepth = ($code[$i + 2][1] ?? null) === '{' ? $depth + 1 : $depth;
            $out[] = [$id, $text, null, false];
            $out[] = [$code[$i + 1][0], $code[$i + 1][1], null, false];
            $i++;

            continue;
        }

        if ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
        } elseif ($id === '}') {
            $depth--;
        }

        if ($id === T_USE && $depth === $namespaceDepth && ($code[$i + 1][1] ?? null) !== '(') {
            if (in_array($code[$i + 1][0] ?? null, [T_FUNCTION, T_CONST], true)) {
                while ($i < $count && $code[$i][1] !== ';') {
                    $i++;
                }

                continue;
            }

            $prefix = '';
            $last = null;

            for ($i++; $i < $count && $code[$i][1] !== ';'; $i++) {
                [$tid, $ttext] = $code[$i];

                if (in_array($tid, $names, true) && ($code[$i - 1][0] ?? null) !== T_AS) {
                    $full = strtolower(ltrim($prefix.$ttext, '\\'));
                    $last = $full;
                    $segments = explode('\\', $full);
                    $aliases[end($segments)] = $full;
                    $out[] = [$tid, $ttext, $full, true];
                } elseif ($tid === T_AS && in_array($code[$i + 1][0] ?? null, $names, true) && $last !== null) {
                    $segments = explode('\\', $last);
                    unset($aliases[end($segments)]);
                    $aliases[strtolower($code[$i + 1][1])] = $last;
                    $i++;
                } elseif ($tid === T_NS_SEPARATOR && ($code[$i + 1][1] ?? null) === '{') {
                    $prefix = ltrim((string) $last, '\\').'\\';
                    $segments = explode('\\', (string) $last);
                    unset($aliases[end($segments)]);
                    array_pop($out);
                    $last = null;
                } elseif ($tid === '}') {
                    $prefix = '';
                }
            }

            continue;
        }

        $resolved = null;

        if (in_array($id, $names, true)) {
            $lower = strtolower($text);
            $resolved = match (true) {
                $id === T_NAME_FULLY_QUALIFIED => ltrim($lower, '\\'),
                $id === T_NAME_RELATIVE => ltrim($namespace.'\\'.substr($lower, strlen('namespace\\')), '\\'),
                default => isset($aliases[explode('\\', $lower)[0]])
                    ? $aliases[explode('\\', $lower)[0]].substr($lower, strlen(explode('\\', $lower)[0]))
                    : ltrim($namespace.'\\'.$lower, '\\'),
            };
        }

        $out[] = [$id, $text, $resolved, false];
    }

    return $out;
}

/** The content of a text token, or null for any other token. */
function telegramArchText(int|string $id, string $text): ?string
{
    return match ($id) {
        T_CONSTANT_ENCAPSED_STRING => substr($text, 1, -1),
        T_ENCAPSED_AND_WHITESPACE => $text,
        default => null,
    };
}

/**
 * The uses of the reply keyboard in a source: `name` for a name token that is the class (an import, an alias, a
 * qualified name, `::class`), `text` for a text that names the class or holds `request_contact`.
 *
 * @return list<string>
 */
function telegramArchReplyKeyboardUses(string $source): array
{
    if (stripos($source, 'ReplyKeyboard') === false && stripos($source, 'request_contact') === false) {
        return [];
    }

    $class = 'app\telegram\keyboards\replykeyboard';
    $found = [];

    foreach (telegramArchTokens($source) as [$id, $text, $resolved]) {
        $content = telegramArchText($id, $text);

        if ($resolved === $class) {
            $found[] = 'name';
        } elseif ($content !== null && (str_contains($content, 'request_contact') || strtolower(ltrim(str_replace('\\\\', '\\', $content), '\\')) === $class)) {
            $found[] = 'text';
        }
    }

    return $found;
}

/**
 * The ways a source makes trusted HTML: `new` of `HtmlString`, `class` for `HtmlString::class` (`new (…)`, the
 * container), `text` for its name as a text, `toHtmlString`, `raw` for `raw()` called on `App\Telegram\Rendering\Html`
 * — and `name` for any other mention of `HtmlString` (an import, a type) unless the file may carry the type.
 *
 * @return list<string>
 */
function telegramArchTrustedHtmlUses(string $source, bool $typed): array
{
    if (stripos($source, 'HtmlString') === false && stripos($source, 'raw') === false) {
        return [];
    }

    $trusted = 'illuminate\support\htmlstring';
    $html = 'app\telegram\rendering\html';
    $tokens = telegramArchTokens($source);
    $found = [];

    foreach ($tokens as $i => [$id, $text, $resolved, $import]) {
        $content = telegramArchText($id, $text);
        $next = $tokens[$i + 1] ?? null;
        $after = $tokens[$i + 2] ?? null;

        if ($id === T_NEW && ($next[2] ?? null) === $trusted) {
            $found[] = 'new';
        } elseif ($id === T_STRING && strcasecmp($text, 'toHtmlString') === 0) {
            $found[] = 'toHtmlString';
        } elseif ($content !== null && strtolower(ltrim(str_replace('\\\\', '\\', $content), '\\')) === $trusted) {
            $found[] = 'text';
        } elseif ($resolved === $html && ($next[0] ?? null) === T_DOUBLE_COLON && ($after[0] ?? null) === T_STRING && strcasecmp($after[1], 'raw') === 0) {
            $found[] = 'raw';
        } elseif ($resolved === $trusted && ($next[0] ?? null) === T_DOUBLE_COLON && ($after[0] ?? null) === T_CLASS) {
            $found[] = 'class';
        } elseif ($resolved === $trusted && ! $typed && ($tokens[$i - 1][0] ?? null) !== T_NEW) {
            $found[] = 'name';
        }
    }

    return $found;
}
