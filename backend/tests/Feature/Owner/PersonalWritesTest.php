<?php

use App\Exceptions\Owner\PersonalDataWriteFailed;
use App\Services\Owner\PersonalWrites;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;

/*
 * WP-84, "Leak protections": a failed query on a table of the owner cabinet is reported and rendered as
 * `PersonalDataWriteFailed` — the SQL's placeholders and the SQLSTATE, never the bindings. The PostgreSQL run with a
 * real constraint, inside a request and inside a queued job, is `tests/Pgsql/Owner/PersonalWriteFailureTest.php`.
 */

const LEAK_NUMBER = '+998901234567';

/** A failed insert as PDO reports it, with the owner's number among the bindings. */
function failedOwnerWrite(string $table = 'owner_listings'): QueryException
{
    $pdo = new PDOException('SQLSTATE[23514]: Check violation: 7 ERROR: new row violates check constraint, Failing row contains ('.LEAK_NUMBER.').');
    $pdo->errorInfo = ['23514', 7, 'new row violates check constraint, Failing row contains ('.LEAK_NUMBER.').'];

    return new QueryException('pgsql', 'insert into "'.$table.'" ("phone", "landmark") values (?, ?)', [LEAK_NUMBER, 'near the bazaar'], $pdo);
}

it('maps a failed query on a cabinet table to its placeholders and SQLSTATE, with no previous exception', function (): void {
    $mapped = PersonalWrites::map(failedOwnerWrite());

    expect($mapped)->toBeInstanceOf(PersonalDataWriteFailed::class)
        ->and($mapped->getPrevious())->toBeNull()
        ->and($mapped->getMessage())->toBe('The data source is unavailable.')
        ->and($mapped->context())->toBe(['sql' => 'insert into "owner_listings" ("phone", "landmark") values (?, ?)', 'sqlstate' => '23514'])
        ->and((string) $mapped)->not->toContain('998901234567')->not->toContain('bazaar');
});

it('leaves a failed query on another table as it is', function (): void {
    $other = failedOwnerWrite('owner_listing_photos');

    expect(PersonalWrites::map($other))->toBe($other)
        ->and(PersonalWrites::map($runtime = new RuntimeException('x')))->toBe($runtime);
});

it('knows the cabinet tables quoted, unquoted and in any case, and nothing that only begins like them', function (string $sql, bool $names): void {
    expect(PersonalWrites::names($sql))->toBe($names);
})->with([
    ['update "owner_listings" set "phone" = ? where "id" = ?', true],
    ['select * from owner_listings where id = ?', true],
    ['DELETE FROM OWNER_CHECK_RESULTS WHERE id = ?', true],
    ['insert into `contact_requests` (`message`) values (?)', true],
    // WP-50: the update ledger binds the chat id, which in a private chat is the user's Telegram id.
    ['delete from "telegram_updates" where "chat_id" = ?', true],
    ['select * from "owner_listing_photos" where "owner_listing_id" = ?', false],
    ['select * from "owner_listings_archive"', false],
    ['select * from "media_files"', false],
]);

it('rethrows every failed query inside a cabinet write mapped, and returns the write\'s value otherwise', function (): void {
    expect(PersonalWrites::run(fn (): int => 42))->toBe(42)
        ->and(fn () => PersonalWrites::run(fn () => throw failedOwnerWrite('users')))->toThrow(PersonalDataWriteFailed::class);
});

it('renders 503 source_unavailable and logs no binding of a failed cabinet query', function (): void {
    $log = tempnam(sys_get_temp_dir(), 'homi-leak-');
    config(['logging.channels.leak_test' => ['driver' => 'single', 'path' => $log, 'level' => 'debug'], 'logging.default' => 'leak_test']);
    Route::post('/api/v1/__leak_test', fn () => throw failedOwnerWrite());

    try {
        $response = $this->postJson('/api/v1/__leak_test')->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
        $logged = (string) file_get_contents($log);
    } finally {
        @unlink($log);
    }

    expect($response->getContent())->not->toContain('998901234567')->not->toContain('insert into')
        ->and($logged)->toContain('PersonalDataWriteFailed(code: 0)')
        ->and($logged)->toContain('insert into \\"owner_listings\\" (\\"phone\\", \\"landmark\\") values (?, ?)')
        ->and($logged)->toContain('23514')
        ->and($logged)->not->toContain('998901234567')->not->toContain('bazaar')->not->toContain('Failing row');
});
