<?php

use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/*
 * WP-51 (security review F6): Telescope keeps no query that names `telegram_user_id`. The router looks the actor up by
 * the Telegram id on every update, and the query watcher keeps the SQL with its bindings filled in, so such an entry
 * would hold a Telegram id. Other queries are kept as before.
 */

function botTelescopeKeeps(IncomingEntry $entry): bool
{
    return collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry));
}

function botQueryEntry(string $sql): IncomingEntry
{
    return IncomingEntry::make(['connection' => 'pgsql', 'bindings' => [], 'sql' => $sql, 'time' => '1.00', 'slow' => true])->type(EntryType::QUERY);
}

it('keeps no query that names the Telegram id, whether every entry is recorded or not', function (bool $recordAll, string $sql): void {
    config(['telescope.record_all' => $recordAll]);

    expect(botTelescopeKeeps(botQueryEntry($sql)))->toBeFalse();
})->with([
    'failed only' => [false],
    'record all' => [true],
])->with([
    'lookup' => ['select * from "users" where "telegram_user_id" = 279058398 limit 1'],
    'insert' => ['insert into "users" ("telegram_user_id", "language_code") values (279058398, \'ru\')'],
    'upper case' => ['SELECT * FROM USERS WHERE TELEGRAM_USER_ID = 279058398'],
    'unquoted' => ['select id from users where telegram_user_id in (279058398)'],
]);

it('still keeps other queries', function (string $sql): void {
    config(['telescope.record_all' => true]);

    expect(botTelescopeKeeps(botQueryEntry($sql)))->toBeTrue();
})->with([
    ['select * from "radars" where "user_id" = 5'],
    ['select * from "users" where "id" = 5'],
    ['select "not_telegram_user_id_x" from "t"'],
]);

it('keeps no exception whose message names the Telegram id, and still keeps other exceptions', function (string $message, bool $kept): void {
    config(['telescope.record_all' => true]);
    $entry = IncomingEntry::make(['class' => 'Illuminate\\Database\\QueryException', 'message' => $message, 'file' => 'x.php', 'line' => 1])->type(EntryType::EXCEPTION);

    expect(botTelescopeKeeps($entry))->toBe($kept);
})->with([
    'insert into users' => ['SQLSTATE[22001]: value too long (Connection: pgsql, SQL: insert into "users" ("telegram_user_id") values (279058398))', false],
    'another failure' => ['SQLSTATE[23505]: duplicate key (SQL: insert into "radars" ("user_id") values (5))', true],
]);
