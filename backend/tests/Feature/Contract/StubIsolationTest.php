<?php

use App\Providers\SourceServiceProvider;

/*
 * WP-48 part A, `StubIsolationTest`: stub answers cannot leak into real code.
 *
 * - `StubResponder` (the stub bodies, scenarios and `access_*` refusals) is named in code only by the stub drivers and
 *   the native stubs (`app/Services/Sources/Stub/`), and by `CardSampleController`, the one native method without
 *   native code before WP-57 — which answers `503` where stubs are off (`SourceHonestyTest`). Any other class of the
 *   stub folder is named outside it only by the boot, the native-stub switch and the stub-photo command.
 * - The boot check refuses `SOURCES_NATIVE_STUBS` outside `local` and `testing`, and `LEGACY_FAKE` in production.
 * - No controller names a stub fixture or reads the fixture store.
 *
 * The scans read PHP tokens, so a class named in a comment or docblock does not count.
 */

/**
 * The PHP files under a folder of `app/`, relative to it.
 *
 * @return list<string>
 */
function isolationFiles(string $folder): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $files[] = substr($file->getPathname(), strlen(app_path()) + 1);
        }
    }

    sort($files);

    return $files;
}

/**
 * The code tokens of a file under `app/`: no comments, docblocks or whitespace.
 *
 * @return list<array{0: int, 1: string, 2: int}>
 */
function isolationTokens(string $file): array
{
    $tokens = token_get_all((string) file_get_contents(app_path($file)));

    return array_values(array_filter($tokens, fn (mixed $token): bool => is_array($token)
        && ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)));
}

/** Whether a file names a class in code, by its short or qualified name. */
function isolationNames(string $file, string $class): bool
{
    foreach (isolationTokens($file) as [$kind, $text]) {
        if (in_array($kind, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            && ($text === $class || str_ends_with($text, '\\'.$class))) {
            return true;
        }
    }

    return false;
}

it('names StubResponder only in the stub drivers, the native stubs and the card sample', function (): void {
    $naming = array_values(array_filter(isolationFiles(''), fn (string $file): bool => isolationNames($file, 'StubResponder')));
    $allowed = fn (string $file): bool => str_starts_with($file, 'Services/Sources/Stub/')
        || $file === 'Http/Controllers/Api/V1/CardSampleController.php';

    expect($naming)->toContain('Services/Sources/Stub/NativeStubs.php')
        ->and(array_values(array_filter($naming, fn (string $file): bool => ! $allowed($file))))->toBe([]);
});

it('names a stub class outside the stub folder only where stubs are switched, bound or published', function (): void {
    $stubClasses = array_map(fn (string $file): string => basename($file, '.php'), isolationFiles('Services/Sources/Stub'));
    $found = [];

    foreach (isolationFiles('') as $file) {
        if (str_starts_with($file, 'Services/Sources/Stub/')) {
            continue;
        }

        foreach ($stubClasses as $class) {
            if (isolationNames($file, $class)) {
                $found[$file][] = $class;
            }
        }
    }

    // The boot binds the fixture store and refuses the native stubs on a server; the middleware is the switch of the
    // native stubs; the card sample has no native code before WP-57; the operator command publishes the stub photos.
    expect($stubClasses)->toContain('StubResponder', 'NativeStubs', 'FixtureStore', 'StubUser')
        ->and($found)->toBe([
            'Console/Commands/Sources/PublishStubMedia.php' => ['StubListingSource'],
            'Http/Controllers/Api/V1/CardSampleController.php' => ['StubResponder'],
            'Http/Middleware/AnswerNativeStubs.php' => ['NativeStubs'],
            'Providers/SourceServiceProvider.php' => ['FixtureStore'],
        ]);
});

it('keeps the scan honest: a name in a docblock does not count, a name in code does', function (): void {
    // `MeController` names `NativeStubs` in its docblock only.
    expect(str_contains((string) file_get_contents(app_path('Http/Controllers/Api/V1/MeController.php')), 'NativeStubs'))->toBeTrue()
        ->and(isolationNames('Http/Controllers/Api/V1/MeController.php', 'NativeStubs'))->toBeFalse()
        ->and(isolationNames('Http/Controllers/Api/V1/CardSampleController.php', 'StubResponder'))->toBeTrue();
});

it('names no stub fixture and no fixture store in a controller', function (): void {
    $fixtures = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('fixtures/v1'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'json') {
            $fixtures[] = substr($file->getPathname(), strlen(resource_path('fixtures/v1')) + 1, -5);
        }
    }

    expect($fixtures)->toContain('listings/catalog', 'me/default');

    $found = [];

    foreach (isolationFiles('Http/Controllers') as $file) {
        foreach (isolationTokens($file) as [$kind, $text]) {
            // A whole string, or the text part of a string with variables in it ("fixtures/v1/me/{$name}.json").
            $literal = match ($kind) {
                T_CONSTANT_ENCAPSED_STRING => trim($text, '\'"'),
                T_ENCAPSED_AND_WHITESPACE => $text,
                default => null,
            };

            if (($literal !== null && (in_array($literal, $fixtures, true) || str_contains($literal, 'fixtures/')))
                || (in_array($kind, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && str_ends_with($text, 'FixtureStore'))) {
                $found[] = "{$file}: {$text}";
            }
        }
    }

    expect($found)->toBe([]);
});

it('refuses to boot with the native stubs outside local and testing', function (string $environment): void {
    config(['sources.native_stubs' => true, 'legacy.fake' => false]);
    $this->app->instance('env', $environment);

    expect(fn () => (new SourceServiceProvider($this->app))->boot())->toThrow(LogicException::class, 'SOURCES_NATIVE_STUBS');

    $this->app->instance('env', 'testing');
})->with(['staging', 'production']);

it('refuses to boot production with the legacy fixtures', function (): void {
    config(['legacy.fake' => true, 'sources.native_stubs' => false]);
    $this->app->instance('env', 'production');

    expect(fn () => (new SourceServiceProvider($this->app))->boot())->toThrow(LogicException::class, 'LEGACY_FAKE');

    $this->app->instance('env', 'testing');
});
