<?php

use App\Models\OwnerVerification;
use App\Models\TelegramUpdate;
use App\Services\Telegram\PhoneHmac;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Storage\EntryModel;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\CacheWatcher;
use Laravel\Telescope\Watchers\ClientRequestWatcher;
use Laravel\Telescope\Watchers\EventWatcher;
use Laravel\Telescope\Watchers\ExceptionWatcher;
use Laravel\Telescope\Watchers\JobWatcher;
use Laravel\Telescope\Watchers\LogWatcher;
use Laravel\Telescope\Watchers\QueryWatcher;
use Tests\Support\NoTrace;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-56, decision L5 (SEC-REQ-036, SEC-REQ-037, SEC-REQ-047; modelled on WP-55's `UserQueryNoTraceTest`): `/owner`, a
 * typed phone number while the intro is open, `/owner` again, someone else's forwarded contact and the sender's own
 * contact are processed through the webhook and the ledger job. Afterwards neither number in any of its forms nor a
 * name of either contact is left in any table — `telegram_updates` with its decrypted payload, `failed_jobs`,
 * Telescope's entries and every other — in the run's log output, in the cache stores (the default and the conversation
 * store), on the storage disks or in a job payload as the queue carried it. The only trace is the keyed hash of the
 * sender's own number in `owner_verifications` (decision 6): that column equals `PhoneHmac::of()` of the number, and the
 * hash is nowhere else — Telescope's query watcher drops every query on that table, whose bindings hold it
 * (`TelescopeServiceProvider::isTelegramIdQuery()`) — and the refused contact's hash is nowhere at all once its update is
 * processed. Telescope records with its job, log, cache, event, query, exception and outgoing-request watchers
 * registered, under the application's filters.
 */

beforeEach(function (): void {
    config([
        'brand.bot_username' => 'homi_test_bot',
        'telegram.phone_hmac_pepper' => str_repeat('n', 32),
        'telescope.record_all' => true,
    ]);
});

it('leaves no trace of a shared contact\'s number or names, only the keyed hash of the own number in owner_verifications', function (): void {
    $own = UpdateFactory::PHONE;
    $other = '+998000000002';
    $needles = [
        $own, ltrim($own, '+'), '+998 00 000 00 01', '00 000 00 01', '000000001',
        $other, ltrim($other, '+'), '000000002',
        'Zebulon', 'Quixtafar', 'Forwarded', 'Owner Quill', 'VCARD',
    ];

    foreach (['local', 'public', 'tmp'] as $disk) {
        Storage::fake($disk);
    }

    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$logs): void {
        $logs[] = $logged->message.' '.NoTrace::text($logged->context);
    });
    $payloads = [];
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$payloads): void {
        $payloads[] = NoTrace::text($event->job->getRawBody());
    });

    foreach ([new JobWatcher, new LogWatcher, new CacheWatcher(['hidden' => []]), new EventWatcher(['ignore' => config('telescope.watchers.'.EventWatcher::class.'.ignore')]), new QueryWatcher(['slow' => 0]), new ExceptionWatcher, new ClientRequestWatcher([])] as $watcher) {
        $watcher->register(app());
    }

    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $contact = $factory->contact();
    $contact['message']['contact']['first_name'] = 'Zebulon';
    $contact['message']['contact']['last_name'] = 'Quixtafar';
    $contact['message']['contact']['vcard'] = "BEGIN:VCARD\nFN:Zebulon Quixtafar\nTEL:+998 00 000 00 01\nEND:VCARD";
    $forwarded = $factory->forwardedContact($other);
    $forwarded['message']['contact']['last_name'] = 'Owner Quill';

    Telescope::startRecording(loadMonitoredTags: false);

    try {
        $factory->post($factory->command('/owner'))->assertOk();
        $factory->post($factory->text('+998 00 000 00 01'))->assertOk();
        $factory->post($factory->command('/owner'))->assertOk();
        $factory->post($forwarded)->assertOk();
        $factory->post($contact)->assertOk();
        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
        Queue::createPayloadUsing(null);
    }

    $ownHash = PhoneHmac::of($own);
    $otherHash = PhoneHmac::of($other);

    expect($api->methods())->toBe(['sendMessage', 'sendMessage', 'sendMessage', 'sendMessage', 'sendMessage'])
        ->and(OwnerVerification::query()->sole()->phone_hmac)->toBe($ownHash)
        ->and(EntryModel::query()->count())->toBeGreaterThan(0)
        ->and(TelegramUpdate::query()->count())->toBe(5)
        ->and($payloads)->not->toBeEmpty();

    $tables = [];

    foreach (Schema::getTableListing() as $table) {
        $name = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
        $rows = DB::table($name)->get()->map(fn (object $row): array => (array) $row)->all();

        if ($name === 'owner_verifications') {
            $rows = array_map(fn (array $row): array => array_diff_key($row, ['phone_hmac' => true]), $rows);
        }

        $tables[$name] = NoTrace::text($rows);
    }

    $ledger = NoTrace::text(TelegramUpdate::query()->get()->map(fn (TelegramUpdate $row): mixed => $row->payload)->all());
    $caches = [Cache::store()->getStore(), Cache::store(config('telegram.conversation.store'))->getStore()];
    $cached = NoTrace::text(array_map(fn ($store): array => method_exists($store, 'all') ? $store->all(false) : [], $caches));
    $files = collect(['local', 'public', 'tmp'])->flatMap(fn (string $disk): array => array_map(fn (string $path): string => $path.' '.Storage::disk($disk)->get($path), Storage::disk($disk)->allFiles()))->implode("\n");

    expect(array_keys($tables))->toContain('telegram_updates', 'owner_verifications', 'failed_jobs', 'telescope_entries')
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    foreach ([...$needles, $ownHash, $otherHash] as $needle) {
        foreach ($tables as $table => $rows) {
            expect(str_contains($rows, $needle))->toBeFalse("The table {$table} holds «{$needle}».");
        }

        expect($ledger)->not->toContain($needle)
            ->and(implode("\n", $logs))->not->toContain($needle)
            ->and($cached)->not->toContain($needle)
            ->and($files)->not->toContain($needle)
            ->and(implode("\n", $payloads))->not->toContain($needle);
    }
});
