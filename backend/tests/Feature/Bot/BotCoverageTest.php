<?php

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\Bot\Transcript;

it('accounts for every audited bot handler, button and text', function (): void {
    $fixture = dirname(__DIR__, 2).'/Fixtures/Bot/coverage.json';
    $coverage = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
    $exceptions = validateBotCoverage($coverage, Transcript::paths());

    fwrite(STDOUT, "91/91 handlers, 76/76 buttons, 88/88 texts\n");

    foreach ($exceptions as $id => $reason) {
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

/**
 * @param  array<string, array<string, mixed>>  $coverage
 * @param  list<string>  $paths
 * @return array<string, string>
 */
function validateBotCoverage(array $coverage, array $paths): array
{
    $groups = ['handlers' => ['BOT', 91], 'buttons' => ['BTN', 76], 'texts' => ['TXT-BOT', 88]];
    $ids = [];

    foreach ($groups as $group => [$prefix, $total]) {
        foreach (range(1, $total) as $number) {
            $ids[sprintf('%s-%03d', $prefix, $number)] = $group;
        }
    }

    expect(array_keys($coverage))->toEqualCanonicalizing(array_keys($ids));

    $transcripts = [];

    foreach ($paths as $path) {
        $data = Transcript::read($path);

        foreach ($data['covers'] as $group => $covered) {
            Assert::assertSame(array_values(array_unique($covered)), $covered, basename($path).' repeats a covered id.');

            foreach ($covered as $id) {
                Assert::assertSame($ids[$id] ?? null, $group, basename($path)." lists {$id} under {$group}.");
                $transcripts[$id][] = basename($path);
            }
        }
    }

    $exceptions = [];

    foreach ($coverage as $id => $entry) {
        Assert::assertMatchesRegularExpression('/^WP-\d{2}$/D', $entry['owner'] ?? '', "{$id} needs an owner package.");
        $kind = array_keys(array_diff_key($entry, ['owner' => true]));
        Assert::assertCount(1, $kind, "{$id} needs exactly one coverage source.");
        Assert::assertContains($kind[0], ['transcripts', 'spec', 'exception'], "{$id} has an unknown coverage source.");

        if (isset($entry['transcripts'])) {
            Assert::assertNotEmpty($entry['transcripts'], "{$id} needs a transcript.");
            expect($entry['transcripts'])->toEqualCanonicalizing($transcripts[$id] ?? [], "{$id} transcript links");
        } elseif (isset($entry['spec'])) {
            $path = base_path($entry['spec']['file']);
            Assert::assertFileExists($path, "{$id} spec file");
            Assert::assertContains($entry['spec']['test'], botCoverageSpecNames($path), "{$id} spec test in {$entry['spec']['file']}");
        } else {
            Assert::assertIsString($entry['exception'], "{$id} exception reason");
            Assert::assertNotSame('', trim($entry['exception']), "{$id} exception reason");
            Assert::assertArrayNotHasKey($id, $transcripts, "{$id} is an exception and must not be claimed by a transcript.");
            $exceptions[$id] = $entry['exception'];
        }
    }

    expect(array_keys($exceptions))->toEqualCanonicalizing(['BOT-009', 'BOT-035', 'BOT-091', 'TXT-BOT-002', 'TXT-BOT-088']);

    return $exceptions;
}

/** @return list<string> */
function botCoverageSpecNames(string $path): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize(file_get_contents($path)), fn (PhpToken $token): bool => ! $token->isIgnorable()));
    $names = [];

    foreach ($tokens as $i => $token) {
        if ($token->is(T_STRING) && in_array($token->text, ['it', 'test'], true)
            && ($tokens[$i + 1]->text ?? null) === '('
            && ($tokens[$i + 2] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING)
            && ($tokens[$i + 3]->text ?? null) === ',') {
            $name = $tokens[$i + 2]->text;
            $names[] = $name[0] === "'" ? strtr(substr($name, 1, -1), ["\\'" => "'", '\\\\' => '\\']) : stripcslashes(substr($name, 1, -1));
        }
    }

    return $names;
}
