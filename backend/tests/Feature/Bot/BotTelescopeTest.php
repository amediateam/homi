<?php

use Laravel\Pulse\Recorders\CacheInteractions;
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

it('keeps no query on the delivered-card log nor one that names a chat id, nor such an exception (WP-53, F6)', function (string $type, string $text): void {
    config(['telescope.record_all' => true]);
    $entry = $type === EntryType::QUERY
        ? botQueryEntry($text)
        : IncomingEntry::make(['class' => 'Illuminate\\Database\\QueryException', 'message' => $text, 'trace' => [], 'line' => 1, 'file' => 'x.php'])->type(EntryType::EXCEPTION);

    expect(botTelescopeKeeps($entry))->toBeFalse();
})->with([
    'card log insert' => [EntryType::QUERY, 'insert into "bot_listing_messages" ("user_id", "listing_number") values (5, 100001)'],
    'card log select' => [EntryType::QUERY, 'select * from bot_listing_messages where listing_number = 100001'],
    'chat id of a delivery' => [EntryType::QUERY, 'update "radar_deliveries" set "message_id" = 4711 where "user_id" = 5 and "chat_id" = 279058398'],
    'exception on the card log' => [EntryType::EXCEPTION, 'SQLSTATE[23505]: (SQL: insert into "bot_listing_messages" ("chat_id") values (279058398))'],
    'hide rule insert (an author key)' => [EntryType::QUERY, 'insert into "radar_hide_rules" ("radar_id", "kind", "target") values (\'01J\', \'author\', \'phone:abc\')'],
    'hide rule select' => [EntryType::QUERY, 'select * from radar_hide_rules where radar_id in (\'01J\')'],
    'author mark insert (an author key)' => [EntryType::QUERY, 'insert or ignore into "author_marks" ("author_key", "user_id") values (\'phone:abc\', 5)'],
    'author mark select' => [EntryType::QUERY, 'select * from "author_marks" where "author_key" = \'phone:abc\''],
    'blocked author select' => [EntryType::QUERY, 'select * from "blocked_authors" where "author_key" = \'phone:abc\''],
    'vote insert (an author key)' => [EntryType::QUERY, 'insert into "listing_votes" ("user_id", "author_key") values (5, \'phone:abc\')'],
    'exception on a vote' => [EntryType::EXCEPTION, 'SQLSTATE[23505]: (SQL: insert into "listing_votes" ("author_key") values (\'phone:abc\'))'],
    'owner verification upsert (a phone hash, WP-56)' => [EntryType::QUERY, 'insert into "owner_verifications" ("phone_hmac", "user_id") values (\''.str_repeat('a', 64).'\', 5) on conflict ("user_id") do update set "phone_hmac" = "excluded"."phone_hmac"'],
    'owner verification select' => [EntryType::QUERY, 'select * from "owner_verifications" where "user_id" = 5 limit 1'],
    'phone denial hit' => [EntryType::QUERY, 'update "owner_phone_denials" set "last_hit_at" = now() where "phone_author_key" = \'phone:abc\''],
    'phone advisory lock' => [EntryType::QUERY, "select pg_advisory_xact_lock(hashtextextended('owner-phone:phone:abc', 84))"],
    'native author refresh' => [EntryType::QUERY, 'update "listing_refs" set "author_key" = \'phone:abc\' where "listing_number" = 10000001'],
    'author query exception' => [EntryType::EXCEPTION, 'SQLSTATE[23505]: (SQL: update listing_refs set author_key = \'phone:abc\')'],
]);

it('still keeps other queries', function (string $sql): void {
    config(['telescope.record_all' => true]);

    expect(botTelescopeKeeps(botQueryEntry($sql)))->toBeTrue();
})->with([
    ['select * from "radars" where "user_id" = 5'],
    ['select * from "users" where "id" = 5'],
    ['select "not_telegram_user_id_x" from "t"'],
    ['select "group_chat_ids" from "t"'],
]);

it('keeps no exception whose message names the Telegram id, and still keeps other exceptions', function (string $message, bool $kept): void {
    config(['telescope.record_all' => true]);
    $entry = IncomingEntry::make(['class' => 'Illuminate\\Database\\QueryException', 'message' => $message, 'file' => 'x.php', 'line' => 1])->type(EntryType::EXCEPTION);

    expect(botTelescopeKeeps($entry))->toBe($kept);
})->with([
    'insert into users' => ['SQLSTATE[22001]: value too long (Connection: pgsql, SQL: insert into "users" ("telegram_user_id") values (279058398))', false],
    'another failure' => ['SQLSTATE[23505]: duplicate key (SQL: insert into "radars" ("user_id") values (5))', true],
]);

it('keeps no cache event and no Redis command on a conversation or request-times key, whatever the cache prefix', function (string $prefix, string $key): void {
    config(['telescope.record_all' => true, 'cache.prefix' => $prefix]);
    $cache = IncomingEntry::make(['type' => 'set', 'key' => $key, 'value' => '{"kind":"wizard_new"}', 'expiration' => 1800])->type(EntryType::CACHE);
    $redis = IncomingEntry::make(['connection' => 'cache', 'command' => 'setex '.config('cache.prefix').$key.' 1800 {"kind":"wizard_new"}', 'time' => '0.10'])->type(EntryType::REDIS);

    expect(botTelescopeKeeps($cache))->toBeFalse()
        ->and(botTelescopeKeeps($redis))->toBeFalse();
})->with(['laravel-cache-', 'homi-cache-'])->with([
    'conversation' => ['bot:conv:123456789:42'],
    'request times' => ['requests:42'],
    'response minutes' => ['requests:response:42'],
    'wizard save memo' => ['bot:wz:sv:9101'],
    'wizard saved review' => ['bot:wz:saved:42:a1b2c3'],
    'wizard flow' => ['bot:wz:flow:0f1e2d3c4b5a'],
    'wizard cancel' => ['bot:wz:cx:9101'],
    'wizard saving mark' => ['bot:wz:saving:42:a1b2c3'],
    'tip sending stamp' => ['bot:wz:tip:42'],
    'radar press memo' => ['bot:sb:row:9101'],
    'radar latest row' => ['bot:sb:latest:42:01JDQZ9M4V6S8K2N3P5R7T9W1X'],
    'poll marks' => ['bot:fp:marks:42'],
    'poll open' => ['bot:fp:open:42'],
    'poll row' => ['bot:fp:row:9101'],
    'paced user' => ['tg:pace:user:123456789:42'],
    'paced global' => ['tg:pace:global:123456789'],
    'paced waiting' => ['tg:pace:waiting:123456789'],
    'paced lock' => ['tg:pace:lock:123456789'],
    'paced retry deadline' => ['tg:pause_until:123456789'],
    'paced breaker' => ['tg:breaker:123456789'],
    'incident pause' => ['delivery:paused'],
    'delivery user lock' => ['radar:deliver:42'],
    'delivery queue lock' => ['laravel_unique_job:App\\Jobs\\Radar\\DeliverRadarItems:42'],
]);

it('keeps the conversation key out of the failed-only mode too', function (): void {
    config(['telescope.record_all' => false]);

    expect(botTelescopeKeeps(IncomingEntry::make(['type' => 'set', 'key' => 'bot:conv:123456789:42', 'value' => '{}'])->type(EntryType::CACHE)))->toBeFalse();
});

it('still keeps the cache events of other bot keys', function (): void {
    config(['telescope.record_all' => true]);

    expect(botTelescopeKeeps(IncomingEntry::make(['type' => 'hit', 'key' => 'bot:asset:123456789:welcome', 'value' => 'file-id'])->type(EntryType::CACHE)))->toBeTrue()
        ->and(botTelescopeKeeps(IncomingEntry::make(['connection' => 'cache', 'command' => 'get laravel-cache-bot:asset:123456789:welcome', 'time' => '0.10'])->type(EntryType::REDIS)))->toBeTrue();
});

it('records no bot key in Pulse', function (string $key): void {
    $ignore = config('pulse.recorders.'.CacheInteractions::class.'.ignore');

    expect(collect($ignore)->contains(fn (string $pattern): bool => preg_match($pattern, $key) === 1))->toBeTrue();
})->with(['bot:conv:123456789:42', 'bot:42:interactive', 'bot:limits:row:7', 'bot:replies:7', 'bot:asset:123456789:welcome', 'tg:pace:user:123456789:42', 'radar:deliver:42', 'laravel_unique_job:App\\Jobs\\Radar\\DeliverRadarItems:42']);
