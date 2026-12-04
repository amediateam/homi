<?php

use App\Enums\TelegramUpdateStatus;
use App\Models\TelegramUpdate;
use App\Telegram\Updates\LedgerResult;
use App\Telegram\Updates\UpdateLedger;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-50, row 3 of "Feature — WebhookLedgerTest" (SEC-REQ-009, `HANDOFF.md` T1 scenario F): Telegram delivers one update
 * ten times at once. Each child process accepts it through `UpdateLedger::accept()` in its own PostgreSQL connection,
 * with the token, ledger key and pepper of `phpunit.xml`; the unique (bot_id, update_id) lets exactly one insert win.
 * The children wait for one moment two seconds ahead so the inserts overlap instead of following the boots, and use
 * the `null` queue, so the race is the ledger's alone.
 */
it('stores one row when ten deliveries of one update are accepted at once', function (): void {
    $json = json_encode((new UpdateFactory)->contact(), JSON_THROW_ON_ERROR);
    $startAt = microtime(true) + 2.0;

    $task = static function () use ($json, $startAt): string {
        config(['queue.default' => 'null']);
        $update = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return app(UpdateLedger::class)->accept($update)->value;
    };

    $results = concurrently(array_fill(0, 10, $task));

    $counts = array_count_values($results);
    ksort($counts);
    expect($counts)->toBe([LedgerResult::Duplicate->value => 9, LedgerResult::Stored->value => 1])
        ->and(TelegramUpdate::query()->count())->toBe(1)
        ->and(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Received)
        ->and(TelegramUpdate::query()->sole()->payload['message']['contact'])->toHaveKey('phone_hmac');
});

it('changes the payload column to text on PostgreSQL and refuses a table with a row', function (): void {
    expect(DB::selectOne("select data_type from information_schema.columns where table_name = 'telegram_updates' and column_name = 'payload'")->data_type)->toBe('text');

    $migration = require database_path('migrations/2026_12_04_212522_change_payload_to_text_on_telegram_updates_table.php');
    TelegramUpdate::factory()->create();

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'telegram_updates is not empty');

    TelegramUpdate::query()->delete();
    $migration->down();
    expect(DB::selectOne("select data_type from information_schema.columns where table_name = 'telegram_updates' and column_name = 'payload'")->data_type)->toBe('jsonb');
    $migration->up();
    expect(DB::selectOne("select data_type, is_nullable from information_schema.columns where table_name = 'telegram_updates' and column_name = 'payload'"))
        ->data_type->toBe('text')
        ->is_nullable->toBe('NO');
});
