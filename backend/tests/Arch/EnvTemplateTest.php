<?php

/*
 * Every environment name HOMI's configuration reads stands in `.env.example`, as `NAME=` or, where the default is meant,
 * as `# NAME=`: a name that is only in a config file is one no operator knows of. A new config file is covered by itself.
 */

/**
 * The files the packages publish. Their names are the packages' own documentation, but for the ones the pattern matches,
 * which HOMI added or sets on its servers; null = none.
 */
const ENV_TEMPLATE_PACKAGE_FILES = [
    'ai' => '/^AI_/',
    'app' => null,
    'auth' => null,
    'boost' => null,
    'broadcasting' => null,
    'cache' => null,
    'database' => '/^(DB_SSLMODE|REDIS_(DB|CACHE_DB|PREFIX))$/',
    'horizon' => null,
    'inertia' => null,
    'logging' => '/^LOG_DAILY_DAYS$/',
    'mail' => null,
    'pennant' => null,
    'pulse' => null,
    'queue' => '/^REDIS_QUEUE/',
    'reverb' => null,
    'sanctum' => '/^SANCTUM_TOKEN_PREFIX$/',
    'scout' => null,
    'scramble' => null,
    'services' => null,
    'session' => null,
    'telescope' => '/^TELESCOPE_(ENABLED|RECORD_ALL)$/',
];

/** @return array<string, list<string>> config file => the names it passes to `env()` or to a helper of its own */
function envTemplateNames(): array
{
    $names = [];

    foreach (glob(dirname(__DIR__, 2).'/config/*.php') ?: [] as $path) {
        // Every call whose first argument is an upper-case text: `env('X')`, `Env::getRepository()->get('X')`, `$value('X')`.
        preg_match_all('/\(\s*[\'"]([A-Z][A-Z0-9_]*)[\'"]/', php_strip_whitespace($path), $matches);
        $names[basename($path, '.php')] = array_values(array_unique($matches[1]));
    }

    return $names;
}

it('names every environment key of HOMI\'s own configuration in .env.example', function (): void {
    preg_match_all('/^(?:# )?([A-Z][A-Z0-9_]*)=/m', (string) file_get_contents(dirname(__DIR__, 2).'/.env.example'), $matches);
    $missing = [];

    foreach (envTemplateNames() as $file => $names) {
        if (array_key_exists($file, ENV_TEMPLATE_PACKAGE_FILES)) {
            $own = ENV_TEMPLATE_PACKAGE_FILES[$file];
            $names = $own === null ? [] : array_filter($names, fn (string $name): bool => preg_match($own, $name) === 1);
        }

        foreach (array_diff($names, $matches[1]) as $name) {
            $missing[] = "{$name} (config/{$file}.php)";
        }
    }

    expect($missing)->toBe([]);
});

it('reads the names in every form the configuration uses, and lists no package file that is gone', function (): void {
    $names = envTemplateNames();

    expect($names['telegram'])->toContain('TELEGRAM_BOT_TOKEN', 'TELEGRAM_HTTP_TIMEOUT')
        ->and($names['legacy'])->toContain('LEGACY_API_URL')
        ->and($names['owner'])->toContain('OWNER_LISTINGS_PUBLIC', 'REQUEST_EXPIRE_HOURS')
        ->and(array_diff(array_keys(ENV_TEMPLATE_PACKAGE_FILES), array_keys($names)))->toBe([]);

    foreach (array_filter(ENV_TEMPLATE_PACKAGE_FILES) as $file => $own) {
        expect(preg_grep($own, $names[$file]))->not->toBeEmpty();
    }
});
