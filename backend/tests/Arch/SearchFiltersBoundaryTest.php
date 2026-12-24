<?php

use App\Services\Search\SearchFilters;

/*
 * WP-70, "Tests" row 8 (and "Corrections as built"): `SearchFiltersNormaliser` is the only way from raw input — an
 * address, a body, a parsed phrase — to a `SearchFilters`. The way back from values that were normalised once,
 * `SearchFilters::fromNormalised()`, checks types and no rule, so each file that calls it stands in the list below with
 * its number of calls and its reason; another file, or one more call, fails until somebody has looked at where its
 * values come from. File scans over PHP tokens, as in `LlmBoundaryTest`: a comment naming the method is not a call, a
 * callable string is. `FlowOption::fromArray()` hands its values on to the method and is not followed further.
 */

/**
 * The files that may call `SearchFilters::fromNormalised()`: the calls of each, and why its values are normalised.
 *
 * @return array<string, array{0: int, 1: string}>
 */
function filtersArchCallers(): array
{
    return [
        'app/Models/Radar.php' => [1, 'the stored column of a radar, written from a SearchFilters'],
        'app/Models/RadarFilterSet.php' => [1, 'the stored column of a filter set, written from a SearchFilters'],
        'app/Services/Radar/RadarPreviews.php' => [1, 'the stored filters of a radar'],
        'app/Services/Radar/RadarRelaxOptions.php' => [1, 'toArray() of a SearchFilters with the configured window of days'],
        'app/Services/Radar/StarterSelector.php' => [1, 'the stored filters of a radar with the configured window of days'],
        'app/Services/Search/SearchFiltersNormaliser.php' => [1, 'the normaliser itself, the one way from raw input'],
        'app/Services/Sources/Data/FlowOption.php' => [1, 'the relax options of a source or of a wizard draft'],
        'app/Services/Sources/Legacy/Translators/FiltersTranslator.php' => [1, 'the filters object of a legacy answer; a mistyped one is a LegacyContractError'],
        'app/Services/Sources/Stub/StubRadars.php' => [1, 'the committed radar fixtures'],
        'app/Telegram/Conversations/RadarWizard/WizardState.php' => [2, 'the bot\'s own stored draft and its snapshot'],
        'app/Telegram/Handlers/Subs/RadarEdit.php' => [1, 'the stored filters of a radar without the codes the reference retired'],
        'database/factories/RadarFactory.php' => [2, 'the values a test or a seeder chose'],
        'database/factories/RadarFilterSetFactory.php' => [2, 'the values a test or a seeder chose'],
    ];
}

/** @return array<string, string> the PHP sources outside `tests` and `vendor`, by their path from `backend` */
function filtersArchSources(): array
{
    $root = dirname(__DIR__, 2);
    $sources = [];

    foreach (['app', 'config', 'database', 'routes'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}", FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $sources[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
    }

    $sources['bootstrap/app.php'] = (string) file_get_contents("{$root}/bootstrap/app.php");
    ksort($sources);

    return $sources;
}

/**
 * The tokens of a source that carry code, without white space, comments and doc blocks.
 *
 * @return list<PhpToken>
 */
function filtersArchTokens(string $source): array
{
    return array_values(array_filter(PhpToken::tokenize($source), fn (PhpToken $token): bool => ! $token->isIgnorable()));
}

/** How often a source calls `fromNormalised()` statically, on whatever class name, or names it in a callable string. */
function filtersArchCalls(string $source): int
{
    $tokens = filtersArchTokens($source);
    $calls = 0;

    foreach ($tokens as $i => $token) {
        $called = $token->is(T_STRING) && strcasecmp($token->text, 'fromNormalised') === 0 && ($tokens[$i - 1] ?? null)?->is(T_DOUBLE_COLON) === true;
        $named = $token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^(?:.*::)?fromNormalised$/i', trim($token->text, '\'"')) === 1;
        $calls += $called || $named ? 1 : 0;
    }

    return $calls;
}

/** Whether a source writes `new SearchFilters`, by its short name, a qualified one or an alias. */
function filtersArchConstructs(string $source): bool
{
    $tokens = filtersArchTokens($source);
    $isClass = fn (?PhpToken $token): bool => $token?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE]) === true
        && preg_match('/(?:^|\\\\)SearchFilters$/i', $token->text) === 1;
    $aliases = [];

    foreach ($tokens as $i => $token) {
        if ($token->is(T_AS) && $isClass($tokens[$i - 1] ?? null)) {
            $aliases[] = strtolower($tokens[$i + 1]->text ?? '');
        }
    }

    foreach ($tokens as $i => $token) {
        $name = $tokens[$i + 1] ?? null;

        if ($token->is(T_NEW) && ($isClass($name) || in_array(strtolower($name->text ?? ''), $aliases, true))) {
            return true;
        }
    }

    return false;
}

it('calls SearchFilters::fromNormalised() only in the listed files, as often as listed', function (): void {
    $found = array_filter(array_map(filtersArchCalls(...), filtersArchSources()));

    expect($found)->toBe(array_map(fn (array $caller): int => $caller[0], filtersArchCallers()));
});

it('writes new SearchFilters nowhere', function (): void {
    expect(array_keys(array_filter(filtersArchSources(), filtersArchConstructs(...))))->toBe([]);
});

it('leaves fromNormalised() as the only way into the class: a private constructor and no other factory', function (): void {
    $class = new ReflectionClass(SearchFilters::class);
    $factories = array_filter($class->getMethods(), fn (ReflectionMethod $method): bool => in_array(ltrim((string) $method->getReturnType(), '?'), ['self', 'static', SearchFilters::class], true));

    expect($class->isFinal())->toBeTrue()
        ->and($class->getConstructor()?->isPrivate())->toBeTrue()
        ->and(array_values(array_map(fn (ReflectionMethod $method): string => $method->getName(), $factories)))->toBe(['fromNormalised']);
});

it('counts a call, a callable and a string, and no comment', function (string $code, int $calls): void {
    expect(filtersArchCalls("<?php\nnamespace App\\X;\n".$code))->toBe($calls);
})->with([
    'a call' => ['$f = SearchFilters::fromNormalised($data);', 1],
    'two calls, one through an alias' => ['$f = [Filters::fromNormalised($a), \\App\\Services\\Search\\SearchFilters::fromNormalised($b)];', 2],
    'over two lines' => ["\$f = SearchFilters\n    ::fromNormalised(\$data);", 1],
    'a first-class callable' => ['$f = array_map(SearchFilters::fromNormalised(...), $rows);', 1],
    'a callable array' => ['$f = array_map([SearchFilters::class, \'fromNormalised\'], $rows);', 1],
    'a callable string' => ['$f = array_map(\'App\\Services\\Search\\SearchFilters::fromNormalised\', $rows);', 1],
    'a comment' => ['// SearchFilters::fromNormalised($data)', 0],
    'a doc block' => ["/** `SearchFilters::fromNormalised()` */\nfinal class A {}", 0],
    'the declaration' => ['final class A { public static function fromNormalised(array $data): self {} }', 0],
    'the normaliser' => ['$f = $normaliser->normalise($raw);', 0],
]);

it('sees new SearchFilters by any name of the class', function (string $code, bool $constructs): void {
    expect(filtersArchConstructs("<?php\nnamespace App\\X;\n".$code))->toBe($constructs);
})->with([
    'the short name' => ['use App\\Services\\Search\\SearchFilters; $f = new SearchFilters(city: \'tashkent\');', true],
    'the full name' => ['$f = new \\App\\Services\\Search\\SearchFilters($city);', true],
    'an alias' => ['use App\\Services\\Search\\SearchFilters as Filters; $f = new Filters($city);', true],
    'an alias in a group' => ['use App\\Services\\Search\\{SearchFilters as Filters}; $f = new Filters($city);', true],
    'the normaliser' => ['$f = new SearchFiltersNormaliser($sources);', false],
    'a comment' => ['// new SearchFilters($city)', false],
    'another alias' => ['use App\\Y\\Other as Filters; $f = new Filters($city);', false],
]);
