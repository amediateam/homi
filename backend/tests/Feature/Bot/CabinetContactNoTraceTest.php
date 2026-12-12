<?php

use App\Enums\Telegram\ConversationKind;
use App\Enums\TelegramUpdateStatus;
use App\Exceptions\Owner\PersonalDataWriteFailed;
use App\Models\OwnerListing;
use App\Models\OwnerPhoneDenial;
use App\Models\TelegramUpdate;
use App\Services\Listings\AuthorKey;
use App\Services\Listings\ListingRefs;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\CabinetContactResult;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use App\Telegram\Updates\UpdateProcessingFailed;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Tests\Support\NoTrace;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/** @param  array<array-key, mixed>  $payload */
function cabinetLedgerWithoutContactHash(array $payload): array
{
    unset($payload['message']['contact']['phone_hmac']);

    return $payload;
}

it('keeps cabinet contact data out of every trace for each webhook outcome', function (
    string $case,
    int $status,
    ?string $result,
    ?string $reason,
    ?string $exception,
): void {
    config([
        'contacts.author_key_secret' => str_repeat('w', 32),
        'queue.default' => 'database',
        'queue.failed.driver' => 'database-uuids',
        'logging.default' => 'null',
        'telegram.http.base_url' => 'https://telegram.cabinet.test',
        'telescope.record_all' => true,
    ]);

    foreach (['local', 'public', 'tmp'] as $disk) {
        Storage::fake($disk);
    }

    $factory = new UpdateFactory;
    $user = $factory->known();
    $listings = OwnerListing::factory()->for($user);
    $published = $case === 'published';
    $closed = $case === 'closed';
    $listing = ($published ? $listings->active()->withPhone() : $listings)
        ->create(['phone_window_until' => $closed ? now()->subMinute() : now()->addMinutes(10)]);

    if ($published) {
        app(ListingRefs::class)->rememberNative($listing->number, new AuthorKey($listing->phone_author_key, 'phone'), 'chilonzor');
    }

    $own = $case !== 'not_own';
    $raw = $case === 'not_uz' ? '+7 (912) 684-35-09' : '+998 90 741-63-82';
    $phone = PhoneHmac::normalise($raw);
    $hash = PhoneHmac::of($raw);
    $key = AuthorKey::forPhone($phone);
    $update = $own ? $factory->contact(phone: $raw) : $factory->forwardedContact($raw);
    $update['message']['contact']['first_name'] = 'Cabinet Zebulon';
    $update['message']['contact']['last_name'] = 'Cabinet Quill';
    $update['message']['contact']['vcard'] = "BEGIN:VCARD\nFN:Cabinet Zebulon\nTEL:{$raw}\nEND:VCARD";
    $needles = [$raw, $phone, ltrim($phone, '+'), 'Cabinet Zebulon', 'Cabinet Quill', 'BEGIN:VCARD', $key->key, $hash];

    if ($case === 'not_uz') {
        array_push($needles, '9126843509', '912 684 35 09', '912) 684-35-09');
    } else {
        array_push($needles, '907416382', '90 741-63-82', '90 741 63 82', '+998 90 741 63 82');
    }

    if (! $own) {
        $needles[] = (string) $update['message']['contact']['user_id'];
    }

    $denial = $reason === 'denied' ? OwnerPhoneDenial::factory()->create(['phone_author_key' => $key->key]) : null;
    if ($reason === 'limit') {
        config(['owner.limits.listings' => 1]);
        OwnerListing::factory()->active()->withPhone($phone)->create();
    }

    if ($closed) {
        $store = ConversationStore::for($user->id);
        $conversation = $store->begin(ConversationKind::OwnerPhone, null);
        $conversation->awaiting = 'contact';
        $store->update($conversation);
    }

    if ($case === 'interceptor failure') {
        app()->extend(ContactInterceptor::class, static fn (ContactInterceptor $real): ContactInterceptor => new class($real) implements ContactInterceptor
        {
            public function __construct(private readonly ContactInterceptor $real) {}

            public function intercept(int $senderId, #[SensitiveParameter] ?int $contactUserId, #[SensitiveParameter] string $raw): ?CabinetContactResult
            {
                $this->real->intercept($senderId, $contactUserId, $raw);

                throw new RuntimeException('Synthetic interceptor failure');
            }
        });
    }

    if ($case === 'SQL failure') {
        OwnerListing::updating(static function (OwnerListing $listing): void {
            $listing->status = null;
        });
    }

    $api = FakeBotApi::install();
    $observed = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$observed): void {
        $context = array_map(fn (mixed $part): mixed => $part instanceof Throwable ? (string) $part : $part, $event->context);
        $observed[] = $event->message.' '.NoTrace::text($context);
    });
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$observed): void {
        $observed[] = NoTrace::text($event->job->getRawBody());
    });

    foreach (config('telescope.watchers') as $watcher => $options) {
        app()->make($watcher, ['options' => is_array($options) ? $options : []])->register(app());
    }

    $watchedRequests = [];
    Telescope::afterRecording(static function (Telescope $telescope, IncomingEntry $entry) use (&$watchedRequests): void {
        if ($entry->type === EntryType::REQUEST) {
            $watchedRequests[] = [$entry->content['uri'], $entry->content['response_status']];
        }
    });
    $ignored = ini_set('zend.exception_ignore_args', '0');
    Telescope::startRecording(loadMonitoredTags: false);

    try {
        $response = $factory->post($update)->assertStatus($status);
        $observed[] = NoTrace::text($response->json());
        $connection = Queue::connection('database');

        if ($status === 200) {
            $row = TelegramUpdate::query()->sole();
            $contact = $row->payload['message']['contact'];
            expect($contact['phone_hmac'])->toBe($hash)
                ->and($contact['cabinet'] ?? null)->toBe($result === null ? null : [
                    'listing_id' => $listing->id, 'result' => $result, 'reason' => $reason,
                ]);
            $observed[] = NoTrace::text(cabinetLedgerWithoutContactHash($row->payload));
            $queued = $connection->pop('telegram');
            expect($queued)->not->toBeNull();
            $observed[] = NoTrace::text($queued->getRawBody());

            if ($case === 'reply failure') {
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
        } else {
            expect($connection->pop('telegram'))->toBeNull()
                ->and(TelegramUpdate::query()->count())->toBe(0);
        }

        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
        Telescope::$afterRecordingHook = null;
        Queue::createPayloadUsing(null);
        ini_set('zend.exception_ignore_args', (string) $ignored);
    }

    if ($denial !== null) {
        expect($denial->refresh()->last_hit_at)->not->toBeNull();
        $denial->delete();
    }

    expect($listing->refresh()->getRawOriginal('phone'))->toBe(in_array($result, ['set', 'rejected'], true) ? $phone : null);
    if ($published) {
        expect(DB::table('listing_refs')->where('listing_number', $listing->number)->value('author_key'))->toBe($key->key);
    }

    if ($status === 200 && $case !== 'reply failure') {
        $reply = $closed ? 'no_window' : $result;
        expect($api->calls()[0][1]['text'])->toBe(BotText::get('owner_phone.'.$reply, [], 'ru'))
            ->and(app(BotMetrics::class)->read('cabinet_contact_total'))->toBe(['result='.$reply => 1]);
    }

    $entries = DB::table('telescope_entries')->get();
    expect($watchedRequests)->toBe([[UpdateFactory::PATH, $status]])
        ->and($entries->where('type', EntryType::REQUEST))->toBeEmpty()
        ->and($entries->where('type', EntryType::CLIENT_REQUEST))->toBeEmpty()
        ->and($entries->where('type', EntryType::QUERY))->not->toBeEmpty()
        ->and(DB::table('owner_verifications')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe($case === 'reply failure' ? 1 : 0);
    if ($exception !== null) {
        $classes = $entries->where('type', EntryType::EXCEPTION)->map(fn (object $entry): mixed => json_decode($entry->content, true)['class'])->all();
        expect($classes)->toContain($exception);
    }

    foreach (TelegramUpdate::query()->get() as $row) {
        if ($case === 'reply failure') {
            expect($row->status)->toBe(TelegramUpdateStatus::Failed)
                ->and($row->payload['message']['contact']['phone_hmac'])->toBe($hash);
        } else {
            expect($row->status)->toBe(TelegramUpdateStatus::Done)
                ->and($row->payload['message'])->not->toHaveKey('contact');
        }

        $observed[] = NoTrace::text(cabinetLedgerWithoutContactHash($row->payload));
    }

    foreach (Schema::getTableListing() as $table) {
        $name = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
        $rows = DB::table($name)->get()->map(fn (object $row): array => match ($name) {
            'owner_listings' => array_diff_key((array) $row, ['phone' => true, 'phone_author_key' => true]),
            'listing_refs' => array_diff_key((array) $row, ['author_key' => true]),
            default => (array) $row,
        });
        expect(NoTrace::text($rows->all()))->not->toContain(...$needles);
    }

    $stores = [Cache::store()->getStore(), Cache::store(config('telegram.conversation.store'))->getStore()];
    $observed[] = NoTrace::text(array_map(fn ($store): array => method_exists($store, 'all') ? $store->all(false) : [], $stores));
    $observed[] = NoTrace::text($api->calls());
    $observed[] = collect(['local', 'public', 'tmp'])->flatMap(fn (string $disk): array => array_map(fn (string $path): string => $path.' '.Storage::disk($disk)->get($path), Storage::disk($disk)->allFiles()))->implode("\n");

    expect(implode("\n", $observed))->not->toContain(...$needles);
})->with([
    'draft set' => ['draft', 200, 'set', null, null],
    'published replacement' => ['published', 200, 'set', null, null],
    'third-party contact' => ['not_own', 200, 'not_own', null, null],
    'non-Uzbek contact' => ['not_uz', 200, 'not_uz', null, null],
    'denied' => ['denied', 200, 'rejected', 'denied', null],
    'limit' => ['limit', 200, 'rejected', 'limit', null],
    'closed window' => ['closed', 200, null, null, null],
    'interceptor failure' => ['interceptor failure', 500, null, null, RuntimeException::class],
    'SQL failure' => ['SQL failure', 503, null, null, PersonalDataWriteFailed::class],
    'failed queued reply' => ['reply failure', 200, 'set', null, UpdateProcessingFailed::class],
]);
