<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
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
 *
 * Security review S9: the forwarded contact's `user_id` (a third party's Telegram id) is a needle too, and the ledger is
 * read decrypted also as it stood before each job ran (the payload `beforeStore()` wrote, which `afterProcessing()`
 * later rebuilds) — the redactor keeps `is_own`, never that id (S10). A second case lets the update of the own contact
 * fail for good: its ledger row keeps the redacted payload encrypted until the prune (promise row 11), so the keyed
 * hash may stand there as `contact.phone_hmac` too, and nowhere else but `owner_verifications`.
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
        (string) (UpdateFactory::FIRST_USER_ID + 500),
    ];

    foreach (['local', 'public', 'tmp'] as $disk) {
        Storage::fake($disk);
    }

    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$logs): void {
        $logs[] = $logged->message.' '.NoTrace::text($logged->context);
    });
    $payloads = [];
    $before = [];
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$payloads, &$before): void {
        $payloads[] = NoTrace::text($event->job->getRawBody());
        $before[] = NoTrace::text(TelegramUpdate::query()->get()->map(fn (TelegramUpdate $row): mixed => $row->payload)->all());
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
        ->and($payloads)->not->toBeEmpty()
        ->and(implode("\n", $before))->toContain('is_own');

    // The typed number is a text of its own update, kept encrypted until that update is processed; the contacts' forms
    // and names, and the third party's id, are never in the ledger, not even before the job runs.
    foreach (array_diff($needles, ['+998 00 000 00 01', '00 000 00 01']) as $needle) {
        expect(implode("\n", $before))->not->toContain($needle);
    }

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

it('leaves the hash of a contact whose update failed only in its encrypted ledger row and owner_verifications (S9)', function (): void {
    $own = UpdateFactory::PHONE;
    $needles = [$own, ltrim($own, '+'), '+998 00 000 00 01', '000000001', 'Zebulon', 'Quixtafar', 'VCARD'];
    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$logs): void {
        $logs[] = $logged->message.' '.NoTrace::text($logged->context);
    });
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $factory->post($factory->command('/owner'))->assertOk();
    $contact = $factory->contact();
    $contact['message']['contact']['first_name'] = 'Zebulon';
    $contact['message']['contact']['last_name'] = 'Quixtafar';
    $contact['message']['contact']['vcard'] = "BEGIN:VCARD\nFN:Zebulon Quixtafar\nTEL:+998 00 000 00 01\nEND:VCARD";
    Queue::fake([ProcessTelegramUpdateJob::class]);
    $api->answer('sendMessage', ...array_fill(0, 12, FakeBotApi::serverError()));
    $factory->post($contact)->assertOk();
    $job = Queue::pushed(ProcessTelegramUpdateJob::class)->last();

    foreach (range(1, 3) as $attempt) {
        try {
            app()->call([$job, 'handle']);
        } catch (Throwable) {
        }
    }

    $job->failed(new RuntimeException('The synthetic send failed.'));

    $hash = PhoneHmac::of($own);
    $row = TelegramUpdate::query()->where('update_id', $contact['update_id'])->sole();
    $raw = (string) DB::table('telegram_updates')->where('update_id', $contact['update_id'])->value('payload');

    expect($row->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($row->payload['message']['contact'])->toBe(['is_own' => true, 'phone_hmac' => $hash])
        ->and($raw)->not->toContain($hash)
        ->and(OwnerVerification::query()->sole()->phone_hmac)->toBe($hash);

    foreach (Schema::getTableListing() as $table) {
        $name = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
        $rows = DB::table($name)->get()->map(fn (object $row): array => (array) $row)->all();

        if ($name === 'owner_verifications') {
            $rows = array_map(fn (array $row): array => array_diff_key($row, ['phone_hmac' => true]), $rows);
        }

        foreach ([...$needles, $hash] as $needle) {
            expect(str_contains(NoTrace::text($rows), $needle))->toBeFalse("The table {$name} holds «{$needle}».");
        }
    }

    foreach ($needles as $needle) {
        expect(NoTrace::text($row->payload))->not->toContain($needle)
            ->and(implode("\n", $logs))->not->toContain($needle);
    }

    expect(implode("\n", $logs))->not->toContain($hash);
});
