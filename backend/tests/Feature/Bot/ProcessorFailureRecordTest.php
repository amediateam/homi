<?php

use App\Enums\TelegramUpdateStatus;
use App\Models\TelegramUpdate;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\Telegram\RecordingUpdateProcessor;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-50 (security review L5): a processor's exception never leaves the job as it was thrown. The job rethrows
 * `UpdateProcessingFailed` without a previous exception, whose message is the original's class and place only, so `failed_jobs`, Horizon, the log and Telescope never see the processor's raw message. Run through a
 * real worker on the database queue, which writes `failed_jobs` after the third exception.
 */

it('keeps the processor\'s raw message out of failed_jobs and the log', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record) use (&$logged): void {
        $logged[] = $record->message.' '.json_encode($record->context).' '.implode(' ', array_map(fn (mixed $value): string => $value instanceof Throwable ? (string) $value : '', $record->context));
    });
    app()->instance(UpdateProcessor::class, new RecordingUpdateProcessor(
        failures: 5,
        message: 'Bot 123456789:TEST-homi-synthetic-token refused chat 10000001, phone +998000000001; User Ivan Petrov (@ivanp) wrote "flat on Chilonzor, call +998 90 123 45 67 or 90-123-45-67"',
    ));
    config(['queue.default' => 'database']);
    $factory = new UpdateFactory;
    $update = $factory->text();
    $factory->post($update)->assertOk();

    foreach (range(1, 3) as $attempt) {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'telegram', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->travel(15)->seconds();
    }

    $failed = (string) DB::table('failed_jobs')->value('exception');
    $everything = $failed."\n".implode("\n", $logged);
    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and($failed)->toMatch('/^App\\\\Telegram\\\\Updates\\\\UpdateProcessingFailed: RuntimeException at RecordingUpdateProcessor\.php:\d+/')
        ->and(TelegramUpdate::query()->where('update_id', $update['update_id'])->sole()->error)->toMatch('/^RuntimeException at RecordingUpdateProcessor\.php:\d+$/');

    // Only the class and the place: a processor's message may quote the update's text, names and numbers in any form.
    foreach (['TEST-homi-synthetic-token', '998000000001', '10000001', 'Ivan', 'Petrov', '@ivanp', 'Chilonzor', '90 123 45 67', '90-123-45-67', 'refused'] as $leak) {
        expect($everything)->not->toContain($leak);
    }

    expect(TelegramUpdate::query()->where('update_id', $update['update_id'])->sole()->status)->toBe(TelegramUpdateStatus::Failed);
});
