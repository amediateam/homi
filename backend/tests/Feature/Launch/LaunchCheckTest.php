<?php

use App\Enums\Access\AccessGrantState;
use App\Enums\ChannelListingStatus;
use App\Enums\IntakeEventStatus;
use App\Features\LlmQueryParsing;
use App\Models\AccessGrant;
use App\Models\ChannelListing;
use App\Models\ExchangeRate;
use App\Models\GeoBoundary;
use App\Models\IntakeEvent;
use App\Models\IntakeRequest;
use App\Models\ReferenceCity;
use App\Models\Source;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\NullRadarSender;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\TelegramBot;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Pennant\Feature;
use Tests\Support\LeakServerConfig;
use Tests\Support\LegacyFixtures;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-71, "Tests" row 1: `launch:check` passes on a production that is ready, fails on each broken line of its table
 * alone, goes on after a check that breaks, and prints neither a secret nor the text of an exception.
 */

const LAUNCH_SUPERVISORS = [
    'supervisor-default', 'supervisor-telegram', 'supervisor-telegram-support', 'supervisor-media', 'supervisor-ingest',
    'supervisor-radar', 'supervisor-llm', 'supervisor-delivery',
];

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
    Http::preventStrayRequests();
    Http::fake([
        'legacy.test/api/cities' => Http::response([['code' => 'tashkent']]),
        'legacy.test/api/meta*' => Http::response(LegacyFixtures::golden('meta.ru')),
    ]);
    launchBoundaries();
    launchIntake();

    config([...launchConfig(), 'telegram.support.username' => 'homi_support_test']);
    Artisan::call('telegram:profile', ['operation' => 'sync']);

    app(BotMetrics::class)->gauge('scheduler_heartbeat_timestamp', now()->getTimestamp());
    launchSupervisors(LAUNCH_SUPERVISORS);
    app()->instance('env', 'production');
});

afterEach(function (): void {
    app()->instance('env', 'testing');
});

/**
 * The configuration of a production that is ready to launch, over the synthetic one of `security:check`. The suite's own
 * connection keeps its name and gets the password the command asks for: it is open already.
 *
 * @return array<string, mixed>
 */
function launchConfig(): array
{
    $server = LeakServerConfig::production();
    $password = $server['database.connections.checked.password'];
    unset($server['database.default'], $server['database.connections.checked.password'], $server['telegram.bot.token']);

    return [
        ...$server,
        'app.env' => 'production',
        'database.connections.'.config('database.default').'.password' => $password,
        'telegram.bot.token' => '700100200:'.str_repeat('launch-', 6),
        'sources.native_stubs' => false,
        'sources.features' => array_map(fn (array $feature): array => [...$feature, 'default' => ['*' => 'legacy']], config('sources.features')),
        'legacy.base_url' => 'https://legacy.test',
        'radar.creation_enabled' => true,
        'radar.matching_enabled' => true,
        'radar.starter_enabled' => true,
        'radar.require_chat' => true,
        'telegram.broadcast_enabled' => false,
        'ai.text_model' => 'text-model-1',
        'ai.transcription_model' => 'voice-model-1',
        'brand.llm_vendor' => 'A model vendor',
        'brand.support_username' => 'homi_support_test',
        'owner.enabled' => true,
        'owner.public' => true,
        'access.mode' => 'open',
        'access.paused' => false,
        'access.max_seats' => null,
        'maps.tiles_url' => 'https://maps.homi.test/uz.pmtiles',
        'photos.hosts' => ['media.collector.test'],
        'matching.enabled' => true,
    ];
}

/** The country and every city of the legacy reference fixture; no district, which is no failure of the launch. */
function launchBoundaries(): void
{
    GeoBoundary::factory()->create(['kind' => GeoBoundary::COUNTRY, 'code' => 'uz']);

    foreach (['tashkent', 'tashkent_region', 'andijan'] as $city) {
        GeoBoundary::factory()->create(['code' => $city]);
    }
}

/** A collector with a token that pushed an hour ago, and one listing of a channel in the feed. */
function launchIntake(): void
{
    $source = Source::factory()->create(['code' => 'collector_one']);
    $source->createToken('collector', ['intake:write'], now()->addDays(30));
    launchPush($source, CarbonImmutable::now()->subHour());
    ChannelListing::factory()->create();
}

function launchPush(Source $source, CarbonImmutable $at): void
{
    (new IntakeRequest)->forceFill([
        'source_id' => $source->id, 'idempotency_key' => 'launch-push', 'request_hash' => str_repeat('a', 64), 'status_code' => 200, 'response' => [], 'created_at' => $at,
    ])->save();
}

/** The landing still reads public files. Only the reference and listings use the native drivers. */
function launchNativeSources(): void
{
    $features = config('sources.features');

    foreach ($features as $name => $feature) {
        if (in_array($feature['capability'], ['reference', 'listings'], true)) {
            $features[$name]['default'] = ['*' => 'native'];
        }
    }

    config(['sources.features' => $features]);
    ReferenceCity::factory()->create(['code' => 'tashkent']);
    ExchangeRate::factory()->create();
}

/** @param  list<string>  $running */
function launchSupervisors(array $running, string $status = 'running'): void
{
    $rows = array_map(fn (string $name): object => (object) ['name' => "web-host-Ab1c:{$name}", 'status' => $status], $running);

    test()->mock(SupervisorRepository::class)->shouldReceive('all')->andReturn($rows);
}

/**
 * Telegram's answer about the webhook: the one that is configured, but for `$overrides`.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{status: int, body: array<string, mixed>}
 */
function launchWebhook(array $overrides = []): array
{
    return FakeBotApi::ok([
        'url' => config('telegram.webhook.url'),
        'pending_update_count' => 0,
        'allowed_updates' => config('telegram.webhook.allowed_updates'),
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $options
 * @return array{exit: int, output: string, failed: list<int>, rows: list<int>}
 */
function launchCheck(array $options = []): array
{
    $exit = Artisan::call('launch:check', $options);
    $output = Artisan::output();
    preg_match_all('/^\|\s*(\d+)\s*\|[^|]+\|\s*(ok|FAIL)\s*\|/m', $output, $rows, PREG_SET_ORDER);

    return [
        'exit' => $exit,
        'output' => $output,
        'failed' => array_values(array_map(fn (array $row): int => (int) $row[1], array_filter($rows, fn (array $row): bool => $row[2] === 'FAIL'))),
        'rows' => array_map(fn (array $row): int => (int) $row[1], $rows),
    ];
}

it('exits 0 when every check passes, and shows the state of the language models', function (): void {
    Feature::globally()->activate(LlmQueryParsing::class);

    ['exit' => $exit, 'output' => $output, 'failed' => $failed, 'rows' => $rows] = launchCheck();

    expect($failed)->toBe([])
        ->and($exit)->toBe(0)
        ->and($rows)->toBe(range(1, 15))
        ->and($output)->toContain('Environment: production', 'query-parsing on: openai, text-model-1', 'voice-queries off: groq, voice-model-1', 'All 15 launch checks passed.');
    $this->api->assertNoViolations();
});

it('skips the legacy API when only the landing names legacy', function (array $settings): void {
    launchNativeSources();
    config($settings);

    ['exit' => $exit, 'output' => $output, 'failed' => $failed] = launchCheck();

    expect($exit)->toBe(0)
        ->and($failed)->toBe([])
        ->and($output)->toMatch('/\|\s*legacy API\s*\|\s*ok\s*\|\s*no reference or listing feature names legacy\s*\|/');
    Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://legacy.test/'));
})->with([
    'without a key' => [['legacy.service_key' => '']],
    'with a configured key' => [[]],
]);

it('checks the legacy API and key when a rule names legacy or cannot be read', function (array|string $rule, array $failedRows): void {
    launchNativeSources();
    config(['legacy.service_key' => '']);
    Feature::globally()->activate('source.listings.count', $rule);

    ['exit' => $exit, 'output' => $output, 'failed' => $failed] = launchCheck();

    expect($exit)->toBe(1)
        ->and($failed)->toBe($failedRows)
        ->and($output)->toContain('legacy:ping fails', 'security:check fails');
})->with([
    'one user' => [['users' => [42 => 'legacy']], [3, 9]],
    'a malformed rule' => ['native', [1, 2, 3, 9]],
]);

it('fails on one broken line, names it and exits 1', function (Closure $break, array $failedRows, string $detail): void {
    $break->call($this);

    ['exit' => $exit, 'output' => $output, 'failed' => $failed, 'rows' => $rows] = launchCheck();

    expect($failed)->toBe($failedRows)
        ->and($exit)->toBe(1)
        ->and($rows)->toBe(range(1, 15))
        ->and($output)->toContain($detail, count($failedRows).' of 15 launch checks failed.');
})->with([
    'a method on a stub by default' => [
        function (): void {
            $features = config('sources.features');
            $features['source.listings.feed']['default'] = ['*' => 'stub'];
            config(['sources.features' => $features]);
        }, [1, 2], 'source.listings.feed: has no usable driver',
    ],
    'a method on a stub while stubs are allowed' => [
        function (): void {
            $features = config('sources.features');
            $features['source.cities']['default'] = ['*' => 'stub'];
            config(['sources.features' => $features, 'sources.allow_stub' => true]);
        }, [1, 9], 'source.cities: answers from a stub',
    ],
    'a stored rule that gives one user a stub' => [
        fn () => Feature::globally()->activate('source.listings.map', ['users' => [42 => 'stub']]), [1, 2], 'source.listings.map: its stored rule names a stub',
    ],
    'a stored rule that gives a share of users a stub' => [
        fn () => Feature::globally()->activate('source.listings.map', ['share' => ['driver' => 'stub', 'percent' => 0]]), [1, 2], 'source.listings.map: its stored rule names a stub',
    ],
    'a malformed stored rule' => [
        fn () => Feature::globally()->activate('source.reference', 'legacy'), [1, 2], 'source.reference: its stored rule is malformed',
    ],
    'stubs allowed' => [fn () => config(['sources.allow_stub' => true]), [1, 9], 'SOURCES_ALLOW_STUB is not false'],
    'native stubs on' => [fn () => config(['sources.native_stubs' => true]), [1], 'SOURCES_NATIVE_STUBS is on'],
    'a driver that is not bound' => [
        function (): void {
            $drivers = config('sources.capabilities.listings.drivers');
            unset($drivers['native']);
            config(['sources.capabilities.listings.drivers' => $drivers]);
            Feature::globally()->activate('source.listings.count', ['everyone' => 'native']);
        }, [2], 'sources:check fails',
    ],
    'the legacy fixtures' => [fn () => config(['legacy.fake' => true]), [3], 'legacy:ping fails'],
    'no collector with a valid token' => [fn () => Source::query()->where('code', 'collector_one')->sole()->tokens()->update(['expires_at' => now()->subMinute()]), [15], 'no active collector has a valid token'],
    'a silent collector' => [fn () => IntakeRequest::query()->update(['created_at' => now()->subHours(4)]), [15], 'collector_one pushed nothing within the last 3 hours'],
    'a failed intake event' => [fn () => IntakeEvent::factory()->create(['source_listing_id' => ChannelListing::query()->sole()->source_listing_id, 'status' => IntakeEventStatus::Failed]), [15], '1 intake events failed'],
    'no photo host' => [fn () => config(['photos.hosts' => []]), [15], 'INTAKE_MEDIA_HOSTS is empty'],
    'repeats that are not joined' => [fn () => config(['matching.enabled' => false]), [15], 'MATCHING_ENABLED is off'],
    'a feed without channels' => [fn () => ChannelListing::query()->update(['status' => ChannelListingStatus::Withdrawn]), [15], 'the feed has no channel listing'],
    'radars that cannot be created' => [fn () => config(['radar.creation_enabled' => false]), [4], 'RADAR_CREATION_ENABLED is off'],
    'matching off' => [fn () => config(['radar.matching_enabled' => false]), [4], 'RADAR_MATCHING_ENABLED is off'],
    'no starter list' => [fn () => config(['radar.starter_enabled' => false]), [4], 'RADAR_STARTER_ENABLED is off'],
    'radars without a chat' => [fn () => config(['radar.require_chat' => false]), [4], 'RADAR_REQUIRE_CHAT is off'],
    'no radar sender' => [fn () => app()->bind(RadarSender::class, NullRadarSender::class), [4], 'no radar sender is bound'],
    'a command that answers with its interim text' => [fn () => config(['bot.interim_commands' => ['subs']]), [5], 'bot.interim_commands is not empty'],
    'another profile in Telegram' => [
        fn () => app(TelegramBot::class)->setMyCommands(['language_code' => 'ru', 'commands' => [['command' => 'old', 'description' => 'Old']]]),
        [6], 'telegram:profile diff --bot=main fails',
    ],
    'another webhook' => [
        fn () => $this->api->answer('getWebhookInfo', launchWebhook(['url' => 'https://other.homi.test/telegram/webhook'])), [7], 'telegram:health --bot=main fails: url',
    ],
    'updates that wait' => [
        fn () => $this->api->answer('getWebhookInfo', launchWebhook(['pending_update_count' => 100])), [7], 'telegram:health --bot=main fails: pending',
    ],
    'no heartbeat for five minutes' => [
        fn () => app(BotMetrics::class)->gauge('scheduler_heartbeat_timestamp', now()->subSeconds(301)->getTimestamp()), [8], 'older than 5 minutes',
    ],
    'a job that failed in the last hour' => [
        fn () => DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subMinutes(50),
        ]), [8], '1 jobs failed within the last hour',
    ],
    'a supervisor that is gone' => [fn () => launchSupervisors(array_diff(LAUNCH_SUPERVISORS, ['supervisor-delivery'])), [8], 'not running: supervisor-delivery'],
    'paused supervisors' => [fn () => launchSupervisors(LAUNCH_SUPERVISORS, 'paused'), [8], 'not running: supervisor-default, supervisor-telegram'],
    'an environment Horizon does not know' => [fn () => config(['app.env' => 'prod']), [8], 'no supervisor for this environment'],
    'a missing secret' => [fn () => config(['erasure.subject_key' => '']), [9], 'security:check fails'],
    'sending paused' => [fn () => app(DeliveryPause::class)->on(), [10], 'delivery:pause is on'],
    'broadcasts on' => [fn () => config(['telegram.broadcast_enabled' => true]), [10], 'TELEGRAM_BROADCAST_ENABLED is on'],
    'a text model without its name' => [fn () => config(['brand.llm_vendor' => ' ', 'ai.default_for_transcription' => null]), [10], 'BRAND_LLM_VENDOR is empty'],
    'a voice model without its name' => [fn () => config(['brand.llm_vendor' => null, 'ai.default' => null]), [10], 'BRAND_LLM_VENDOR is empty'],
    'a behaviour flag on' => [fn () => config(['bot.dev027' => true]), [11], 'bot.dev027 is on without an approval'],
    'hide rules of another scope' => [fn () => config(['bot.hide_rules.scope' => 'all']), [11], 'bot.hide_rules.scope is not radar'],
    'the owner cabinet off' => [fn () => config(['owner.enabled' => false]), [12], 'OWNER_CABINET_ENABLED is off'],
    'owner listings that nobody sees' => [fn () => config(['owner.public' => false]), [12], 'OWNER_LISTINGS_PUBLIC is off'],
    'no country boundary' => [fn () => GeoBoundary::query()->where('kind', GeoBoundary::COUNTRY)->delete(), [12], 'no country boundary is loaded'],
    'cities without a boundary' => [
        fn () => GeoBoundary::query()->whereIn('code', ['tashkent_region', 'andijan'])->delete(), [12], 'cities without a boundary: tashkent_region, andijan',
    ],
    'an access gate for the owners only' => [fn () => config(['access.mode' => null]), [13], 'ACCESS_MODE is not open'],
    'an access gate for the invited' => [fn () => config(['access.mode' => 'invite']), [13], 'ACCESS_MODE is not open'],
    'access paused' => [fn () => config(['access.paused' => 'true']), [13], 'ACCESS_PAUSED is on'],
    'no seat for anyone' => [fn () => config(['access.max_seats' => 0]), [13], 'ACCESS_MAX_SEATS is 0'],
    'every seat taken' => [function (): void {
        config(['access.max_seats' => 2]);
        AccessGrant::factory()->count(2)->create(['state' => AccessGrantState::Admitted]);
    }, [13], 'every seat of ACCESS_MAX_SEATS is taken'],
    // The bot's profile names the contact too, so it differs from the one in Telegram.
    'no support contact' => [fn () => config(['brand.support_username' => ' ']), [6, 14], 'TELEGRAM_SUPPORT_USERNAME is not a Telegram username'],
]);

it('does not take a delivery error of Telegram for an old one because an earlier run saw it', function (int $minutes, array $failedRows): void {
    $info = launchWebhook([
        'last_error_date' => now()->subMinutes($minutes)->getTimestamp(),
        'last_error_message' => 'Connection refused',
    ]);
    $this->api->answer('getWebhookInfo', $info, $info);
    Artisan::call('telegram:health');

    ['output' => $output, 'failed' => $failed] = launchCheck();

    expect($failed)->toBe($failedRows)
        ->and($output)->not->toContain('Connection refused');
})->with([
    'within the hour' => [59, [7]],
    'before it' => [61, []],
]);

it('says that the reference cannot be read when legacy has no key, and still names what it knows', function (): void {
    config(['legacy.service_key' => '', 'owner.public' => false]);

    ['output' => $output, 'failed' => $failed] = launchCheck();

    expect($failed)->toContain(12)
        ->and($output)->toContain('OWNER_LISTINGS_PUBLIC is off', 'the reference cannot be read')
        ->not->toContain('cities without a boundary', 'the check broke');
});

it('prints a missing map file and a limit of seats as a state, not as a failure', function (): void {
    expect(launchCheck()['output'])->toContain("the map draws HOMI's own map file");
    config(['maps.tiles_url' => null, 'access.max_seats' => 100]);

    ['output' => $output, 'failed' => $failed] = launchCheck();

    expect($failed)->toBe([])
        ->and($output)->toContain('MAP_TILES_URL names no map file', 'ACCESS_MAX_SEATS limits how many users get in, seats left: 100');
});

it('passes without a language model', function (): void {
    config(['ai.default' => null, 'ai.default_for_transcription' => null, 'brand.llm_vendor' => null]);

    ['output' => $output, 'failed' => $failed] = launchCheck();

    expect($failed)->toBe([])
        ->and($output)->toContain('query-parsing off: no provider', 'voice-queries off: no provider');
});

it('lists a behaviour flag the go record approves and passes', function (): void {
    config(['bot.dev027' => true, 'bot.dev028' => true]);

    ['failed' => $failed, 'output' => $output] = launchCheck(['--approved' => ['dev027']]);

    expect($failed)->toBe([11])
        ->and($output)->toContain('bot.dev027 is on, approved', 'bot.dev028 is on without an approval');

    expect(launchCheck(['--approved' => ['dev027', 'dev028']])['failed'])->toBe([]);
});

it('refuses an approval of something that is no flag', function (): void {
    ['exit' => $exit, 'rows' => $rows] = launchCheck(['--approved' => ['hide_rules']]);

    expect($exit)->toBe(2)
        ->and($rows)->toBe([]);
});

it('checks the support bot once it is configured', function (): void {
    config(['telegram.support.webhook_url' => 'https://hook.homi.test/telegram/support']);
    $this->api->answer('getWebhookInfo', launchWebhook(), launchWebhook());

    ['output' => $output, 'failed' => $failed] = launchCheck();

    expect($failed)->toBe([6, 7])
        ->and($output)->toContain('telegram:profile diff --bot=support fails', 'telegram:health --bot=support fails')
        ->not->toContain('--bot=main fails');
});

it('counts a check that breaks as failed, goes on and never prints the text of the exception', function (): void {
    $this->mock(SupervisorRepository::class)->shouldReceive('all')->andThrow(new RuntimeException('redis://user:private@host'));

    ['exit' => $exit, 'output' => $output, 'failed' => $failed, 'rows' => $rows] = launchCheck();

    expect($exit)->toBe(1)
        ->and($failed)->toBe([8])
        ->and($rows)->toBe(range(1, 15))
        ->and($output)->toContain('the check broke: RuntimeException')
        ->not->toContain('private');
});

it('prints no secret, whether the checks pass or fail', function (array $broken): void {
    config($broken);

    ['output' => $output] = launchCheck();

    foreach ([...LeakServerConfig::values(LeakServerConfig::production()), config('telegram.bot.token'), 'web-host'] as $value) {
        expect($output)->not->toContain($value);
    }
})->with([
    'ready' => [[]],
    'broken' => [['telegram.webhook.url' => 'https://other.homi.test', 'legacy.service_key' => '', 'sources.allow_stub' => true, 'radar.creation_enabled' => false]],
]);
