<?php

use App\Enums\Identity\BotChatState;
use App\Http\Controllers\Pages\AdGoController;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\AdClick;
use App\Models\User;
use App\Services\Ads\MetaConversions;
use App\Services\Radar\RadarCreateContext;
use App\Services\Radar\RadarService;
use App\Services\Search\SearchFilters;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Pulse\Recorders\CacheInteractions;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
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
use Tests\Support\AdFixtures;
use Tests\Support\DatabaseScan;
use Tests\Support\FilterArrays;
use Tests\Support\NoTrace;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-63, "Tests" row 8 (DEC-122, SEC-REQ-047): a click's tag, address, browser and token, and Meta's access token, reach
 * no log line, no job payload and no Telescope entry — on the way that works, when Meta refuses or fails, and when a
 * query of the click fails. The log lines are read as the application wrote them, before `RedactSecrets`.
 */

const AD_LEAK_ADDRESS = '198.51.100.77';

const AD_LEAK_QUERY = '?fbclid=LeakFbclidQ7_Synthetic-Click';

beforeEach(function (): void {
    AdFixtures::on();
    config(['telescope.record_all' => true, 'logging.default' => 'null']);
    Bus::fake([RefreshWelcomeCounters::class]);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->lines = AdFixtures::logged();
    $this->payloads = new ArrayObject;
    Event::listen(JobProcessing::class, function (JobProcessing $event): void {
        $this->payloads[] = $event->job->getRawBody();
    });
});

/** Runs the closure with every Telescope watcher that could see a click, and stores what they keep. */
function adRecorded(Closure $work): void
{
    foreach ([
        new RequestWatcher(['size_limit' => 64]), new QueryWatcher(['slow' => 0]), new ClientRequestWatcher(['ignore_hosts' => []]),
        new CacheWatcher(['hidden' => []]), new EventWatcher, new ExceptionWatcher, new LogWatcher(['level' => 'debug']), new JobWatcher,
        new ModelWatcher(['events' => ['eloquent.*'], 'hydrations' => true]),
    ] as $watcher) {
        $watcher->register(app());
    }

    Telescope::startRecording(loadMonitoredTags: false);

    try {
        $work();
        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
    }
}

/** Opens the ad link from the address of the leak tests. */
function adOpenLink(string $path = '/go/test_campaign'): string
{
    test()->withServerVariables(['REMOTE_ADDR' => AD_LEAK_ADDRESS]);

    try {
        return (string) test()->get($path.AD_LEAK_QUERY, ['User-Agent' => 'LeakBrowser/9.9 (synthetic)'])->headers->get('Location');
    } finally {
        test()->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    }
}

/** Asserts that no output holds a private value; the first characters are enough, as a trace cuts its arguments. */
function assertAdLeaksNothing(AdClick ...$clicks): void
{
    $needles = ['LeakFbclidQ7', AD_LEAK_ADDRESS, 'LeakBrowser', substr(AdFixtures::accessToken(), 0, 12)];

    foreach ($clicks as $click) {
        array_push($needles, substr($click->token, 0, 12), substr($click->event_key, 0, 12));
    }

    $outputs = [
        'the log' => AdFixtures::text(test()->lines),
        'the job payloads' => NoTrace::text(test()->payloads->getArrayCopy()),
        'Telescope' => NoTrace::text(DB::table('telescope_entries')->get()->map(fn (object $row): array => (array) $row)->all()),
        'the failed jobs' => NoTrace::text(DB::table('failed_jobs')->get()->map(fn (object $row): array => (array) $row)->all()),
    ];

    foreach ($outputs as $name => $output) {
        foreach ($needles as $needle) {
            expect(str_contains($output, $needle))->toBeFalse("A private value of a click is in {$name}: {$needle}.");
        }
    }
}

/** @return list<string> the kept request entries' addresses */
function adKeptUris(): array
{
    return DB::table('telescope_entries')->where('type', EntryType::REQUEST)->pluck('content')->map(fn (string $content): string => json_decode($content, true)['uri'])->values()->all();
}

/** Saves the first radar of the user who started the bot. */
function adLeakRadar(): void
{
    $user = User::query()->sole();
    $user->forceFill(['bot_chat_state' => BotChatState::Active])->save();
    app(RadarService::class)->create($user, SearchFilters::fromNormalised(FilterArrays::defaults(['price_max' => 700])), new RadarCreateContext(entry: 'filters'));
}

it('keeps the click out of the log, the jobs and Telescope from the link to a refusal and a failure of Meta', function (): void {
    // Meta's answers repeat what they were sent, as an error message can.
    Http::fake(['graph.facebook.com/*' => function (Request $request) {
        return Http::response(['error' => ['message' => $request->body(), 'code' => 100]], str_contains($request->body(), 'Subscribe') ? 500 : 400);
    }]);

    adRecorded(function (): void {
        $location = adOpenLink();
        adOpenLink('/go/other_campaign');
        adOpenLink('/go/'.str_repeat('a', 65));
        config(['brand.bot_username' => null]);
        adOpenLink();
        config(['brand.bot_username' => AdFixtures::BOT]);
        $this->factory->post($this->factory->command('/start', explode('?start=', $location)[1]))->assertOk();
        adLeakRadar();
        $this->getJson('/api/v1/reference')->assertOk();
    });

    $click = AdClick::query()->sole();
    $toMeta = Http::recorded(fn (Request $request): bool => parse_url($request->url(), PHP_URL_HOST) === MetaConversions::HOST);
    expect($click->start_sent_at)->not->toBeNull()
        ->and($click->radar_sent_at)->not->toBeNull()
        ->and($toMeta)->toHaveCount(2)
        ->and(AdFixtures::adLines($this->lines))->toBe([['warning', 'ads.meta.refused', ['click' => $click->id, 'status' => 400, 'code' => 100]]])
        ->and(NoTrace::text($this->payloads->getArrayCopy()))->toContain('SendMetaConversion')
        // The watchers did record: the control request, and queries and jobs beside it.
        ->and(adKeptUris())->toBe(['/api/v1/reference'])
        ->and(DB::table('telescope_entries')->where('type', EntryType::QUERY)->count())->toBeGreaterThan(0)
        ->and(DB::table('telescope_entries')->where('type', EntryType::JOB)->count())->toBeGreaterThan(0)
        ->and(DB::table('telescope_entries')->where('type', EntryType::CLIENT_REQUEST)->count())->toBe(0);
    assertAdLeaksNothing($click);
    expect(DatabaseScan::find([$click->token, $click->event_key, 'LeakFbclidQ7', 'LeakBrowser', AD_LEAK_ADDRESS]))->toEqualCanonicalizing([
        "ad_clicks.token = {$click->token}", "ad_clicks.event_key = {$click->event_key}", 'ad_clicks.fbclid = LeakFbclidQ7',
        'ad_clicks.user_agent = LeakBrowser', 'ad_clicks.ip = '.AD_LEAK_ADDRESS,
    ]);
});

it('reports a click that cannot be stored without its data', function (): void {
    $failed = AdFixtures::failQueries('insert into "ad_clicks"');

    adRecorded(function (): void {
        expect(adOpenLink())->toBe('https://t.me/homi_test_bot?start=go_test_campaign');
    });

    expect($failed())->toBe(1)
        ->and(AdFixtures::text($this->lines))->toContain('insert into "ad_clicks"', 'HY000')
        ->and(adKeptUris())->toBe([])
        ->and(DB::table('telescope_entries')->where('type', EntryType::EXCEPTION)->count())->toBe(1);
    assertAdLeaksNothing();
});

it('reports a click that cannot be linked or claimed without its data', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response()]);
    $payload = explode('?start=', adOpenLink())[1];
    $click = AdClick::query()->sole();
    $failed = AdFixtures::failQueries('update "ad_clicks"');

    adRecorded(function () use ($payload): void {
        $this->factory->post($this->factory->command('/start', $payload))->assertOk();
        // The link failed, so the claim of the radar event needs a click that is linked already.
        $this->linked = AdClick::factory()->started(User::query()->sole())->create(['ip' => AD_LEAK_ADDRESS, 'fbclid' => 'LeakFbclidQ7_Second', 'user_agent' => 'LeakBrowser/9.9 (synthetic)']);
        adLeakRadar();
    });

    expect($failed())->toBe(2)
        ->and(AdFixtures::text($this->lines))->toContain('update "ad_clicks"', 'HY000');
    assertAdLeaksNothing($click, $this->linked);
});

it('drops every request of the ad link by its controller or its decoded path, and no other', function (array $content, bool $kept): void {
    $entry = IncomingEntry::make($content + ['response_status' => 500, 'controller_action' => null])->type(EntryType::REQUEST);

    expect(collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry)))->toBe($kept);
})->with([
    'the link' => [['uri' => '/go/test_campaign?fbclid=x'], false],
    'the controller under another address' => [['uri' => '/x', 'controller_action' => AdGoController::class], false],
    'the controller\'s method' => [['uri' => '/x', 'controller_action' => AdGoController::class.'@__invoke'], false],
    'no code' => [['uri' => '/go?fbclid=x'], false],
    'an encoded slash' => [['uri' => '/go%2Ftest_campaign?fbclid=x'], false],
    'an encoded letter' => [['uri' => '/%67o/test_campaign?fbclid=x'], false],
    'a doubled slash' => [['uri' => '//go/test_campaign?fbclid=x'], false],
    'capitals' => [['uri' => '/GO/test_campaign?fbclid=x'], false],
    'a longer word' => [['uri' => '/gopher'], true],
    'a path of the API' => [['uri' => '/api/v1/go/x'], true],
]);

it('drops every other entry that could hold a click, and no neighbour of it', function (string $type, array $content, bool $kept): void {
    $entry = IncomingEntry::make($content)->type($type);

    expect(collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry)))->toBe($kept);
})->with([
    'a request to Meta' => [EntryType::CLIENT_REQUEST, ['uri' => 'https://graph.facebook.com/v27.0/1/events'], false],
    'the host in capitals' => [EntryType::CLIENT_REQUEST, ['uri' => 'https://GRAPH.facebook.com/v27.0/1/events'], false],
    'another host' => [EntryType::CLIENT_REQUEST, ['uri' => 'https://graph.facebook.com.example/'], true],
    'the model of a click' => [EntryType::MODEL, ['action' => 'created', 'model' => AdClick::class.':5'], false],
    'a query on the clicks' => [EntryType::QUERY, ['sql' => 'select * from "ad_clicks" where "token" = \'x\''], false],
    'the counter of an address' => [EntryType::CACHE, ['type' => 'set', 'key' => 'ads-go:198.51.100.77', 'value' => 1], false],
    'the counter in Redis' => [EntryType::REDIS, ['command' => 'incrby homi-cache-ads-go:198.51.100.77 1'], false],
    'another table' => [EntryType::QUERY, ['sql' => 'select * from "radars"'], true],
]);

it('records no counter of an address in Pulse', function (): void {
    $ignore = config('pulse.recorders.'.CacheInteractions::class.'.ignore');

    expect(collect($ignore)->contains(fn (string $pattern): bool => preg_match($pattern, 'ads-go:198.51.100.77') === 1))->toBeTrue();
});
