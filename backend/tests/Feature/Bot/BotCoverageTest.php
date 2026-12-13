<?php

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\Bot\Transcript;

it('accounts for every audited bot handler, button and text', function (): void {
    $fixture = dirname(__DIR__, 2).'/Fixtures/Bot/coverage.json';
    $coverage = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
    $result = validateBotCoverage($coverage, Transcript::paths());

    fwrite(STDOUT, $result['summary']."\n");

    foreach ($result['exceptions'] as $id => $reason) {
        fwrite(STDOUT, "{$id} — {$reason}\n");
    }
});

it('fails naming the id when a transcript is removed from the fixture', function (): void {
    $fixture = dirname(__DIR__, 2).'/Fixtures/Bot/coverage.json';
    $coverage = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
    $coverage['BOT-013']['transcripts'] = [];

    expect(fn (): array => validateBotCoverage($coverage, Transcript::paths()))
        ->toThrow(ExpectationFailedException::class, 'BOT-013');
});

it('fails when an entry names an unknown owner package', function (): void {
    $fixture = dirname(__DIR__, 2).'/Fixtures/Bot/coverage.json';
    $coverage = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
    $coverage['BOT-013']['owner'] = 'WP-99';

    expect(fn (): array => validateBotCoverage($coverage, Transcript::paths()))
        ->toThrow(ExpectationFailedException::class, 'BOT-013');
});

it('fails when a spec id is also claimed by a transcript', function (): void {
    $fixture = dirname(__DIR__, 2).'/Fixtures/Bot/coverage.json';
    $coverage = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
    $coverage['BOT-013'] = [
        'owner' => 'WP-52',
        'spec' => [
            'file' => 'tests/Feature/Bot/ProfileSyncTest.php',
            'test' => 'sets the localized profile and settings once, then detects no drift',
        ],
    ];

    expect(fn (): array => validateBotCoverage($coverage, Transcript::paths()))
        ->toThrow(ExpectationFailedException::class, 'BOT-013');
});

it('excludes tests marked skip or todo in their call chain from spec names', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'bot-coverage-spec-');
    Assert::assertIsString($file);

    try {
        file_put_contents($file, <<<'PHP'
<?php
it('runs normally', function (): void {});
test('runs with dataset', fn (int $n): bool => $n > 0)->with([1, 2]);
it('skipped directly', function (): void {})->skip('later');
it('skipped after with', function (): void {})->with([1])->skip();
test('todo with body', function (): void {})->group('bot')->todo('later');
it('todo without body')->todo('later');
PHP);

        expect(botCoverageSpecNames($file))->toBe(['runs normally', 'runs with dataset']);
    } finally {
        @unlink($file);
    }
});

/**
 * @param  array<string, array<string, mixed>>  $coverage
 * @param  list<string>  $paths
 * @return array{summary: string, exceptions: array<string, string>}
 */
function validateBotCoverage(array $coverage, array $paths): array
{
    $owners = ['WP-51', 'WP-52', 'WP-53', 'WP-54', 'WP-55', 'WP-56', 'WP-57', 'WP-58', 'WP-88', 'WP-89'];
    $groups = ['handlers' => ['BOT', 91], 'buttons' => ['BTN', 76], 'texts' => ['TXT-BOT', 88]];
    $ids = [];
    $totals = [];
    $covered = [];

    foreach ($groups as $group => [$prefix, $total]) {
        $totals[$group] = $total;
        $covered[$group] = 0;

        foreach (range(1, $total) as $number) {
            $ids[sprintf('%s-%03d', $prefix, $number)] = $group;
        }
    }

    expect(array_keys($coverage))->toEqualCanonicalizing(array_keys($ids));

    $transcripts = [];

    foreach ($paths as $path) {
        $data = Transcript::read($path);

        foreach ($data['covers'] as $group => $list) {
            Assert::assertSame(array_values(array_unique($list)), $list, basename($path).' repeats a covered id.');

            foreach ($list as $id) {
                Assert::assertSame($ids[$id] ?? null, $group, basename($path)." lists {$id} under {$group}.");
                $transcripts[$id][] = basename($path);
            }
        }
    }

    $exceptions = [];

    foreach ($coverage as $id => $entry) {
        Assert::assertContains($entry['owner'] ?? null, $owners, "{$id} needs an owner package from the WP-58 tables.");
        $kind = array_keys(array_diff_key($entry, ['owner' => true]));
        Assert::assertCount(1, $kind, "{$id} needs exactly one coverage source.");
        Assert::assertContains($kind[0], ['transcripts', 'spec', 'exception'], "{$id} has an unknown coverage source.");

        if (isset($entry['transcripts'])) {
            Assert::assertNotEmpty($entry['transcripts'], "{$id} needs a transcript.");
            expect($entry['transcripts'])->toEqualCanonicalizing($transcripts[$id] ?? [], "{$id} transcript links");
        } elseif (isset($entry['spec'])) {
            $path = base_path($entry['spec']['file']);
            Assert::assertFileExists($path, "{$id} spec file");
            Assert::assertArrayNotHasKey($id, $transcripts, "{$id} is a spec entry and must not be claimed by a transcript.");
            Assert::assertContains($entry['spec']['test'], botCoverageSpecNames($path), "{$id} spec test in {$entry['spec']['file']}");
        } else {
            Assert::assertIsString($entry['exception'], "{$id} exception reason");
            Assert::assertNotSame('', trim($entry['exception']), "{$id} exception reason");
            Assert::assertArrayNotHasKey($id, $transcripts, "{$id} is an exception and must not be claimed by a transcript.");
            $exceptions[$id] = $entry['exception'];
        }

        $covered[$ids[$id]]++;
    }

    expect(array_keys($exceptions))->toEqualCanonicalizing(['BOT-009', 'BOT-035', 'BOT-091', 'TXT-BOT-002', 'TXT-BOT-088']);

    $summary = sprintf(
        '%d/%d handlers, %d/%d buttons, %d/%d texts',
        $covered['handlers'],
        $totals['handlers'],
        $covered['buttons'],
        $totals['buttons'],
        $covered['texts'],
        $totals['texts'],
    );

    return ['summary' => $summary, 'exceptions' => $exceptions];
}

/** @return list<string> */
function botCoverageSpecNames(string $path): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($path)), fn (PhpToken $token): bool => ! $token->isIgnorable()));
    $count = count($tokens);
    $names = [];

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        $prev = $tokens[$i - 1] ?? null;

        if (! $token->is(T_STRING) || ! in_array($token->text, ['it', 'test'], true)
            || $prev?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])
            || ($tokens[$i + 1]->text ?? null) !== '('
            || ! (($tokens[$i + 2] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING))
            || ($tokens[$i + 3]->text ?? null) !== ',') {
            continue;
        }

        $cursor = $i + 1;
        $depth = 0;

        while ($cursor < $count) {
            $text = $tokens[$cursor]->text;

            if ($text === '(') {
                $depth++;
            } elseif ($text === ')') {
                $depth--;

                if ($depth === 0) {
                    $cursor++;

                    break;
                }
            }

            $cursor++;
        }

        $excluded = false;

        while ($cursor < $count && $tokens[$cursor]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            $method = $tokens[$cursor + 1] ?? null;

            if ($method !== null && $method->is(T_STRING) && in_array(strtolower($method->text), ['skip', 'todo'], true)) {
                $excluded = true;
            }

            $cursor += 2;

            if (($tokens[$cursor]->text ?? null) === '(') {
                $callDepth = 0;

                while ($cursor < $count) {
                    $text = $tokens[$cursor]->text;

                    if ($text === '(') {
                        $callDepth++;
                    } elseif ($text === ')') {
                        $callDepth--;

                        if ($callDepth === 0) {
                            $cursor++;

                            break;
                        }
                    }

                    $cursor++;
                }
            }
        }

        if ($excluded) {
            continue;
        }

        $name = $tokens[$i + 2]->text;
        $names[] = $name[0] === "'" ? strtr(substr($name, 1, -1), ["\\'" => "'", '\\\\' => '\\']) : stripcslashes(substr($name, 1, -1));
    }

    return $names;
}
