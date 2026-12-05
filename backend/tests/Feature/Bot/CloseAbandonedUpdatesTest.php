<?php

use App\Console\Commands\Telegram\CloseAbandonedUpdates;
use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

/*
 * WP-50 (spec bug 1, security L6): `telegram:close-abandoned` closes the ledger rows no job can finish any more — a
 * row left `processing` after its handlers ran (the done write failed), or `received` with no job left — once they are
 * older than the job's window plus a margin. Such a row becomes `failed` with `error` = `abandoned` and keeps no text:
 * its payload is the processed form of the stored update, or only its ids when the payload cannot be decrypted.
 */

/** @return array<array-key, mixed> */
function abandonedPayload(int $updateId): array
{
    return TelegramUpdate::query()->where('update_id', $updateId)->sole()->payload;
}

it('closes a stuck processing row and a stuck received row older than the window, and strips their text', function (TelegramUpdateStatus $status): void {
    $row = TelegramUpdate::factory()->create(['update_id' => 21, 'status' => $status]);
    $this->travel(CloseAbandonedUpdates::AFTER_MINUTES + 1)->minutes();

    $this->artisan('telegram:close-abandoned')->assertSuccessful();

    $row->refresh();
    expect($row->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($row->error)->toBe('abandoned')
        ->and($row->payload['update_id'])->toBe(21)
        ->and($row->payload['message'])->not->toHaveKey('text')
        ->and($row->payload['message']['kind'])->toBe('text');
})->with([TelegramUpdateStatus::Processing, TelegramUpdateStatus::Received]);

it('leaves the rows inside the window, and the rows that are done or failed', function (): void {
    $inside = TelegramUpdate::factory()->processing()->create(['update_id' => 22]);
    $this->travel(CloseAbandonedUpdates::AFTER_MINUTES - 1)->minutes();
    $done = TelegramUpdate::factory()->done()->create(['update_id' => 23]);
    $failed = TelegramUpdate::factory()->create(['update_id' => 24, 'status' => TelegramUpdateStatus::Failed, 'error' => 'RuntimeException']);
    DB::table('telegram_updates')->whereIn('id', [$done->id, $failed->id])->update(['created_at' => now()->subHour()]);

    $this->artisan('telegram:close-abandoned')->assertSuccessful();

    expect($inside->refresh()->status)->toBe(TelegramUpdateStatus::Processing)
        ->and(abandonedPayload(22)['message']['text'])->toBe('hello')
        ->and($done->refresh()->status)->toBe(TelegramUpdateStatus::Done)
        ->and(abandonedPayload(23)['message']['text'])->toBe('hello')
        ->and($failed->refresh()->error)->toBe('RuntimeException');
});

it('keeps only the ids of a payload it cannot decrypt', function (): void {
    $foreign = new Encrypter(random_bytes(32), 'aes-256-cbc');
    $row = TelegramUpdate::factory()->processing()->create(['update_id' => 25]);
    DB::table('telegram_updates')->where('id', $row->id)->update(['payload' => $foreign->encryptString('{"update_id":25,"message":{"text":"Synthetic private words"}}')]);
    $this->travel(CloseAbandonedUpdates::AFTER_MINUTES + 1)->minutes();

    $this->artisan('telegram:close-abandoned')->assertSuccessful();

    expect($row->refresh()->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($row->payload)->toBe(['update_id' => 25]);
});

it('waits longer than any job of the row can still run', function (): void {
    expect(CloseAbandonedUpdates::AFTER_MINUTES)->toBeGreaterThan(ProcessTelegramUpdateJob::WINDOW_MINUTES);
});

it('is scheduled every five minutes on one server without overlapping', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'telegram:close-abandoned'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});
