<?php

use App\Features\LlmQueryParsing;
use App\Features\LlmVoiceQueries;
use App\Models\TelegramUpdate;
use App\Services\Parsing\LlmAgent;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\FlowEstimate;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TranscriptionUsage;
use Laravel\Ai\Responses\TranscriptionResponse;
use Laravel\Ai\Transcription;
use Laravel\Pennant\Feature;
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
use Tests\Support\Bot\WizardHarness;
use Tests\Support\FakeListingSource;

/*
 * WP-55 part B, "Tests" feature row 10 (BR-BOT-055, SEC-REQ-047, decision row 7): after the typed queries of row 8
 * (understood, with an unknown place, not understood) and a voice of row 9 are processed through the webhook and the
 * `llm` jobs, none of the phrases, the transcript, the place name of the note or the audio bytes is left in any table
 * — `telegram_updates` with its decrypted payload, `llm_calls`, `failed_jobs`, Telescope's entries and every other —
 * in the test run's log output, in the cache stores (the default and the conversation store), on the storage disks or
 * in a job payload as the queue carried it. Telescope records with its job, log, cache, event, query, exception and
 * outgoing-request watchers registered, under the application's filters.
 */

beforeEach(function (): void {
    WizardHarness::installReview();
    Http::preventStrayRequests();
    config([
        'ai.default' => 'openai',
        'ai.text_model' => 'model-a',
        'ai.default_for_transcription' => 'openai',
        'ai.transcription_model' => 'stt-a',
        'ai.providers.openai.key' => 'test-key-a',
        'telescope.record_all' => true,
    ]);
    Feature::globally()->activate(LlmQueryParsing::class);
    Feature::globally()->activate(LlmVoiceQueries::class);
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
});

/**
 * Every key and string in the value, each string also decoded from JSON and from PHP serialisation where it is one, so a text stored
 * with escaped Unicode (Telescope's content, a JSON column) or serialised (a cache value) is found as written.
 */
function noTraceText(mixed $value): string
{
    if (is_array($value) || is_object($value)) {
        $array = (array) $value;

        return implode("\n", array_map(static fn (int|string $key, mixed $item): string => $key."\n".noTraceText($item), array_keys($array), $array));
    }

    if (! is_string($value)) {
        return (string) json_encode($value);
    }

    $decoded = json_decode($value, true);
    $unserialised = str_contains($value, ':{') || str_starts_with($value, 's:') ? @unserialize($value, ['allowed_classes' => false]) : false;

    return $value
        .(is_array($decoded) || is_string($decoded) ? "\n".noTraceText($decoded) : '')
        .($unserialised !== false ? "\n".noTraceText($unserialised) : '');
}

it('leaves no trace of a phrase, a transcript, a place or the audio anywhere', function (): void {
    $phrases = ['двушка в Юнусабаде до 600$', 'купить дом в Самарканде', 'привет, ищу что-нибудь'];
    $transcript = 'трёшка в центре Ташкента без риелторов до 900 долларов';
    $needles = [...$phrases, $transcript, 'Самарканд', 'Юнусабаде', 'центре Ташкента', 'synthetic-file-bytes'];

    foreach (['local', 'public', 'tmp'] as $disk) {
        Storage::fake($disk);
    }

    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$logs): void {
        $logs[] = $logged->message.' '.noTraceText($logged->context);
    });
    $payloads = [];
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$payloads): void {
        $payloads[] = noTraceText($event->job->getRawBody());
    });

    LlmAgent::fake([
        ['types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'city' => 'tashkent', 'districts' => ['yunusobod'], 'price_max' => 600, 'price_currency' => 'USD'],
        ['deal' => 'sale', 'types' => ['house'], 'unknown_places' => ['Самарканд']],
        [],
        ['types' => ['apartment'], 'rooms_min' => 3, 'rooms_max' => 3, 'city' => 'tashkent', 'zones' => ['center'], 'owner' => 'no_agents', 'price_max' => 900, 'price_currency' => 'USD'],
    ]);
    Transcription::fake([static fn (TranscriptionPrompt $prompt): TranscriptionResponse => new TranscriptionResponse($transcript, collect(), new TranscriptionUsage(audioSeconds: null), new Meta($prompt->provider->name(), $prompt->model))]);

    foreach ([new JobWatcher, new LogWatcher, new CacheWatcher(['hidden' => []]), new EventWatcher(['ignore' => config('telescope.watchers.'.EventWatcher::class.'.ignore')]), new QueryWatcher(['slow' => 0]), new ExceptionWatcher, new ClientRequestWatcher([])] as $watcher) {
        $watcher->register(app());
    }

    Telescope::startRecording(loadMonitoredTags: false);

    try {
        $chat = conversation();

        foreach ($phrases as $phrase) {
            $chat->send($phrase);
            WizardHarness::skip($chat);
        }

        $chat->sendVoice(7);
        WizardHarness::skip($chat);
        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
        Queue::createPayloadUsing(null);
    }

    $methods = $chat->api()->methods();
    expect(array_count_values($methods)['setMessageReaction'] ?? 0)->toBe(3)
        ->and($methods)->toContain('downloadFile')
        ->and(EntryModel::query()->count())->toBeGreaterThan(0)
        ->and(DB::table('llm_calls')->count())->toBe(5)
        ->and(TelegramUpdate::query()->count())->toBe(4)
        ->and($payloads)->not->toBeEmpty();

    $tables = [];

    foreach (Schema::getTableListing() as $table) {
        $name = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
        $tables[$name] = noTraceText(DB::table($name)->get()->map(fn (object $row): array => (array) $row)->all());
    }

    $ledger = noTraceText(TelegramUpdate::query()->get()->map(fn (TelegramUpdate $row): mixed => $row->payload)->all());
    $caches = [Cache::store()->getStore(), Cache::store(config('telegram.conversation.store'))->getStore()];
    $cached = noTraceText(array_map(fn ($store): array => method_exists($store, 'all') ? $store->all(false) : [], $caches));
    $files = collect(['local', 'public', 'tmp'])->flatMap(fn (string $disk): array => array_map(fn (string $path): string => $path.' '.Storage::disk($disk)->get($path), Storage::disk($disk)->allFiles()))->implode("\n");

    expect(array_keys($tables))->toContain('telegram_updates', 'llm_calls', 'failed_jobs', 'telescope_entries')
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    foreach ($needles as $needle) {
        foreach ($tables as $table => $rows) {
            expect(str_contains((string) $rows, $needle))->toBeFalse("The table {$table} holds «{$needle}».");
        }

        expect($ledger)->not->toContain($needle)
            ->and(implode("\n", $logs))->not->toContain($needle)
            ->and($cached)->not->toContain($needle)
            ->and($files)->not->toContain($needle)
            ->and(implode("\n", $payloads))->not->toContain($needle);
    }
});
