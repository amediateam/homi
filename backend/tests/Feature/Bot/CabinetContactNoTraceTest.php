<?php

use App\Enums\TelegramUpdateStatus;
use App\Models\OwnerListing;
use App\Models\TelegramUpdate;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Updates\UpdateProcessingFailed;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\CacheWatcher;
use Laravel\Telescope\Watchers\ClientRequestWatcher;
use Laravel\Telescope\Watchers\EventWatcher;
use Laravel\Telescope\Watchers\ExceptionWatcher;
use Laravel\Telescope\Watchers\JobWatcher;
use Laravel\Telescope\Watchers\LogWatcher;
use Laravel\Telescope\Watchers\ModelWatcher;
use Laravel\Telescope\Watchers\QueryWatcher;
use Laravel\Telescope\Watchers\RequestWatcher;
use Tests\Support\NoTrace;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

it('keeps cabinet contact data out of the ledger and observability even after a failed reply', function (bool $failed): void {
    config([
        'contacts.author_key_secret' => str_repeat('w', 32),
        'queue.default' => 'database',
        'queue.failed.driver' => 'database-uuids',
        'telescope.record_all' => true,
    ]);

    $factory = new UpdateFactory;
    $listing = OwnerListing::factory()->for($factory->known())->create(['phone_window_until' => now()->addMinutes(10)]);
    $api = FakeBotApi::install();
    $thirdParty = $factory->forwardedContact('+7000000000');
    $thirdParty['message']['contact']['last_name'] = 'Third Party Quill';
    $own = $factory->contact(phone: '+998 00 000-00-81');
    $own['message']['contact']['first_name'] = 'Cabinet Zebulon';
    $own['message']['contact']['last_name'] = 'Cabinet Quill';

    $observed = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$observed): void {
        $context = array_map(fn (mixed $part): mixed => $part instanceof Throwable ? (string) $part : $part, $event->context);
        $observed[] = $event->message.' '.NoTrace::text($context);
    });
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$observed): void {
        $observed[] = NoTrace::text($event->job->getRawBody());
    });

    foreach ([
        new RequestWatcher(['size_limit' => 64]),
        new JobWatcher,
        new LogWatcher,
        new CacheWatcher(['hidden' => []]),
        new EventWatcher(['ignore' => config('telescope.watchers.'.EventWatcher::class.'.ignore')]),
        new QueryWatcher(['slow' => 0]),
        new ModelWatcher(['events' => ['eloquent.*']]),
        new ExceptionWatcher,
        new ClientRequestWatcher([]),
    ] as $watcher) {
        $watcher->register(app());
    }

    Telescope::startRecording(loadMonitoredTags: false);

    try {
        $connection = Queue::connection('database');

        foreach ([$thirdParty, $own] as $update) {
            $factory->post($update)->assertOk();
            $row = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
            $observed[] = NoTrace::text($row->payload);
            $queued = $connection->pop('telegram');
            expect($queued)->not->toBeNull();
            $observed[] = NoTrace::text($queued->getRawBody());

            if ($failed && $update === $own) {
                $api->answer('sendMessage', ...array_fill(0, 4, FakeBotApi::serverError()));

                try {
                    $queued->fire();
                    test()->fail('Expected the reply to fail.');
                } catch (UpdateProcessingFailed $failure) {
                    report($failure);
                    $queued->fail($failure);
                    app('queue.failer')->log('database', 'telegram', $queued->getRawBody(), $failure);
                }
            } else {
                $queued->fire();
                $queued->delete();
            }
        }

        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
    }

    $ownRow = TelegramUpdate::query()->where('update_id', $own['update_id'])->sole();
    expect($listing->refresh()->getRawOriginal('phone'))->toBe('+998000000081')
        ->and(DB::table('owner_verifications')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe($failed ? 1 : 0)
        ->and(DB::table('telescope_entries')->count())->toBeGreaterThan(0)
        ->and($ownRow->status)->toBe($failed ? TelegramUpdateStatus::Failed : TelegramUpdateStatus::Done);

    if ($failed) {
        expect($ownRow->payload['message']['contact']['phone_hmac'])->toBe(PhoneHmac::of('+998000000081'))
            ->and($ownRow->payload['message']['contact']['cabinet']['result'])->toBe('set');
    } else {
        expect($ownRow->payload['message'])->not->toHaveKey('contact');
    }

    foreach (Schema::getTableListing() as $table) {
        $name = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
        $observed[] = NoTrace::text(DB::table($name)->get()->map(fn (object $row): array => $name === 'owner_listings'
            ? array_diff_key((array) $row, ['phone' => true])
            : (array) $row)->all());
    }

    $observed[] = NoTrace::text(TelegramUpdate::query()->get()->map(fn (TelegramUpdate $row): mixed => $row->payload)->all());
    $stores = [Cache::getStore(), Cache::store(config('telegram.conversation.store'))->getStore()];
    $observed[] = NoTrace::text(array_map(fn ($store): array => method_exists($store, 'all') ? $store->all(false) : [], $stores));
    $observed[] = NoTrace::text($api->calls());

    expect(implode("\n", $observed))->not->toContain(
        '+998000000081', '998000000081', '000000081', '00 000-00-81', '00 000 00 81',
        '+7000000000', '7000000000', 'Cabinet Zebulon', 'Cabinet Quill', 'Third Party Quill',
        'Forwarded', 'BEGIN:VCARD', (string) (UpdateFactory::FIRST_USER_ID + 500),
    );
})->with(['processed' => false, 'failed' => true]);
