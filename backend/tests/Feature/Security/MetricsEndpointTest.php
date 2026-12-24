<?php

use App\Services\Telegram\Metrics\ArrayBotMetrics;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricCatalogue;
use App\Services\Telegram\Metrics\MetricLabels;
use App\Services\Telegram\Metrics\RedisBotMetrics;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Tests\Support\EnvOverride;
use Tests\Support\LeakMetricWriters;
use Tests\Support\LeakStorageProbe;

/*
 * WP-70, "Tests" row 7: `GET /api/internal/metrics` answers the scraper only — the configured token from a listed
 * address — with the Prometheus text of `MetricCatalogue`; everybody else gets the `404` of an unknown API route, and a
 * storage that cannot be read is a `503`, never a short `200`. The static scan keeps the catalogue complete.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->token = str_repeat('metrics-', 5);
    config(['ai.daily_spend_limit' => 5.0, 'metrics.token' => $this->token, 'metrics.allowed_ips' => ['192.0.2.10', '198.51.100.0/24', '2001:db8:1::5', '2001:db8:2::/48']]);

    $this->scrape = fn (string $address = '192.0.2.10', ?string $token = null, string $method = 'GET'): TestResponse => $this
        ->call($method, '/api/internal/metrics', server: ['REMOTE_ADDR' => $address, 'HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token)]);

    /** The gauges read at the scrape itself, on a closed breaker and a day without spend: in every answer. */
    $this->live = implode("\n", [
        '# HELP legacy_breaker_open 1 from the opening of the legacy breaker until a probe closes it.',
        '# TYPE legacy_breaker_open gauge',
        'legacy_breaker_open 0',
        '# HELP legacy_breaker_open_seconds Seconds since the legacy breaker opened, 0 while it is closed.',
        '# TYPE legacy_breaker_open_seconds gauge',
        'legacy_breaker_open_seconds 0',
        '# HELP llm_spend_cap_micro_usd Daily cap of the language model spend, in millionths of a US dollar.',
        '# TYPE llm_spend_cap_micro_usd gauge',
        'llm_spend_cap_micro_usd 5000000',
        '# HELP llm_spend_micro_usd Language model spend of the current UTC day, in millionths of a US dollar.',
        '# TYPE llm_spend_micro_usd gauge',
        'llm_spend_micro_usd 0',
        '',
    ]);

    /** Status, body and header names and values but the two that differ between any two answers. */
    $this->shape = fn (TestResponse $response): array => [
        $response->getStatusCode(),
        $response->getContent(),
        array_diff_key($response->headers->all(), ['x-request-id' => true, 'date' => true]),
    ];
});

it('answers the exact exposition: HELP, TYPE, sorted labels, both bots, and no metric without a value', function (): void {
    $metrics = app(BotMetrics::class);
    $metrics->increment('telegram_send_total', ['result' => 'ok', 'method' => 'sendMessage'], 3);
    $metrics->increment('telegram_send_total', ['result' => '429', 'method' => 'sendMessage']);
    $metrics->increment('support_send_total', ['result' => 'ok', 'method' => 'copyMessage']);
    $metrics->gauge('scheduler_heartbeat_timestamp', 1_790_000_000);
    $metrics->gauge('telegram_webhook_last_error_age_seconds', -1);
    $metrics->increment('not_in_the_catalogue_total');

    $response = ($this->scrape)()->assertOk();

    expect($response->getContent())->toBe($this->live.implode("\n", [
        '# HELP scheduler_heartbeat_timestamp Unix time of the last scheduler run.',
        '# TYPE scheduler_heartbeat_timestamp gauge',
        'scheduler_heartbeat_timestamp 1790000000',
        '# HELP support_send_total Support bot: Bot API calls, by method and result.',
        '# TYPE support_send_total counter',
        'support_send_total{method="copyMessage",result="ok"} 1',
        '# HELP telegram_send_total Bot API calls, by method and result.',
        '# TYPE telegram_send_total counter',
        'telegram_send_total{method="sendMessage",result="429"} 1',
        'telegram_send_total{method="sendMessage",result="ok"} 3',
        '# HELP telegram_webhook_last_error_age_seconds Seconds since the last webhook error Telegram reports, -1 without one.',
        '# TYPE telegram_webhook_last_error_age_seconds gauge',
        'telegram_webhook_last_error_age_seconds -1',
        '',
    ]));
});

it('sends the content type of the text format and forbids caching', function (): void {
    $response = ($this->scrape)()->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('text/plain; version=0.0.4; charset=utf-8')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())->toBe($this->live);
});

it('escapes a backslash, a quote and a line break in a label value', function (): void {
    $this->mock(BotMetrics::class)->shouldReceive('read')
        ->andReturnUsing(fn (string $name): array => $name === 'bot_notice_total' ? ["kind=a\\b\"c\nd,result=x=y" => 2] : []);

    expect(($this->scrape)()->assertOk()->getContent())->toBe(
        "# HELP bot_notice_total Bot notices, by kind and result.\n# TYPE bot_notice_total counter\n"
        .'bot_notice_total{kind="a\\\\b\"c\nd",result="x=y"} 2'."\n".$this->live,
    );
});

it('lets the scraper in from each kind of listed address', function (string $address): void {
    ($this->scrape)($address)->assertOk();
})->with([
    'a single IPv4 address' => '192.0.2.10',
    'an IPv4 range' => '198.51.100.77',
    'a single IPv6 address' => '2001:db8:1::5',
    'an IPv6 range' => '2001:db8:2:ffff::1',
]);

it('answers HEAD as GET, without a body', function (): void {
    expect(($this->scrape)(method: 'HEAD')->assertOk()->getContent())->toBe('');
});

it('answers a refused request exactly as an unknown API route', function (string $method, Closure $arrange): void {
    [$address, $authorization] = $arrange($this->token);
    app(BotMetrics::class)->gauge('scheduler_heartbeat_timestamp', 1_790_000_000);
    $server = ['REMOTE_ADDR' => $address, ...($authorization === null ? [] : ['HTTP_AUTHORIZATION' => $authorization])];

    $refused = ($this->shape)($this->call($method, '/api/internal/metrics', server: $server));

    expect($refused)->toBe(($this->shape)($this->call($method, '/api/internal/no-such-route', server: $server)))
        ->and($refused[0])->toBe(404)
        ->and(json_decode((string) $refused[1], true))->toBe(['success' => false, 'message' => 'Resource not found.', 'code' => 'not_found']);
})->with([
    'a wrong token' => ['GET', fn (string $token): array => ['192.0.2.10', 'Bearer '.$token.'x']],
    'the start of the token' => ['GET', fn (string $token): array => ['192.0.2.10', 'Bearer '.substr($token, 0, -1)]],
    'no token' => ['GET', fn (string $token): array => ['192.0.2.10', null]],
    'an empty token' => ['GET', fn (string $token): array => ['192.0.2.10', 'Bearer ']],
    'the token as basic auth' => ['GET', fn (string $token): array => ['192.0.2.10', 'Basic '.base64_encode('scraper:'.$token)]],
    'a foreign IPv4 address' => ['GET', fn (string $token): array => ['203.0.113.1', 'Bearer '.$token]],
    'an address next to the listed one' => ['GET', fn (string $token): array => ['192.0.2.11', 'Bearer '.$token]],
    'a foreign IPv6 address' => ['GET', fn (string $token): array => ['2001:db8:3::1', 'Bearer '.$token]],
    'POST' => ['POST', fn (string $token): array => ['192.0.2.10', 'Bearer '.$token]],
    'PUT' => ['PUT', fn (string $token): array => ['192.0.2.10', 'Bearer '.$token]],
    'PATCH' => ['PATCH', fn (string $token): array => ['192.0.2.10', 'Bearer '.$token]],
    'DELETE' => ['DELETE', fn (string $token): array => ['192.0.2.10', 'Bearer '.$token]],
    'PROPFIND, a verb no route has' => ['PROPFIND', fn (string $token): array => ['192.0.2.10', 'Bearer '.$token]],
    'PURGE' => ['PURGE', fn (string $token): array => ['192.0.2.10', 'Bearer '.$token]],
    'OPTIONS' => ['OPTIONS', fn (string $token): array => ['192.0.2.10', 'Bearer '.$token]],
]);

it('is off while the token or the address list is blank', function (array $config, ?string $given): void {
    config($config);

    expect(($this->shape)(($this->scrape)(token: $given ?? $this->token)))
        ->toBe(($this->shape)($this->get('/api/internal/no-such-route')));
})->with([
    'no token configured, none given' => [['metrics.token' => ''], ''],
    'no token configured, one given' => [['metrics.token' => ''], null],
    'a token that is not a text' => [['metrics.token' => null], null],
    'no address configured' => [['metrics.allowed_ips' => []], null],
]);

it('does not believe a forwarded address of an untrusted caller', function (): void {
    config(['trustedproxy.proxies' => null]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])
        ->get('/api/internal/metrics', ['Authorization' => 'Bearer '.$this->token, 'X-Forwarded-For' => '192.0.2.10'])
        ->assertNotFound();
});

it('reads METRICS_ALLOWED_IPS as a trimmed list without the entries that are no address', function (?string $value, array $expected): void {
    $config = EnvOverride::with('METRICS_ALLOWED_IPS', $value, fn (): array => require config_path('metrics.php'));

    expect($config['allowed_ips'])->toBe($expected);
})->with([
    'addresses and ranges of both families' => [' 192.0.2.10 , 198.51.100.0/24,2001:db8::1,2001:db8::/48 ', ['192.0.2.10', '198.51.100.0/24', '2001:db8::1', '2001:db8::/48']],
    'no address, a host name, a wildcard' => ['*, scraper.homi.test,, 300.1.1.1', []],
    'a mask that is none' => ['192.0.2.0/33, 192.0.2.0/, 192.0.2.0/-1, 2001:db8::/129, 192.0.2.0/2x', []],
    'blank' => ['', []],
    'unset' => [null, []],
]);

it('answers 503 when Redis does not answer before the reads, and reads nothing', function (): void {
    $redis = new LeakStorageProbe([false]);
    Redis::shouldReceive('connection')->andReturn($redis);
    $this->app->instance(BotMetrics::class, new RedisBotMetrics);

    $response = ($this->scrape)()->assertStatus(503);

    expect($response->getContent())->toBe("# The metrics storage cannot be read.\n")
        ->and($response->headers->get('Content-Type'))->toBe('text/plain; version=0.0.4; charset=utf-8')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($redis->reads)->toBe(0);
});

it('answers 503 without a value when Redis goes away during the reads', function (): void {
    $redis = new LeakStorageProbe([true, false], [MetricLabels::key('scheduler_heartbeat_timestamp') => ['_' => '1790000000']]);
    Redis::shouldReceive('connection')->andReturn($redis);
    $this->app->instance(BotMetrics::class, new RedisBotMetrics);

    $response = ($this->scrape)()->assertStatus(503);

    expect($response->getContent())->toBe("# The metrics storage cannot be read.\n")
        ->and($redis->reads)->toBe(count(MetricCatalogue::all()));
});

it('answers 200 from a Redis that answers before and after the reads', function (): void {
    $redis = new LeakStorageProbe([true], [MetricLabels::key('scheduler_heartbeat_timestamp') => ['_' => '1790000000']]);
    Redis::shouldReceive('connection')->andReturn($redis);
    $this->app->instance(BotMetrics::class, new RedisBotMetrics);

    expect(($this->scrape)()->assertOk()->getContent())->toContain("\nscheduler_heartbeat_timestamp 1790000000\n")
        ->and($redis->pinged)->toBe(2);
});

it('lists every metric the code writes in the catalogue, with the type of its call', function (): void {
    ['written' => $written, 'unread' => $unread] = LeakMetricWriters::scan();
    $catalogue = array_map(fn (array $metric): array => [$metric['type']], MetricCatalogue::all());
    ksort($written);

    expect($unread)->toBe([], 'A metric is written under a name the scan cannot read: give it a literal name.')
        ->and($written)->toHaveKeys(['scheduler_heartbeat_timestamp', 'webhook_requests_total', 'support_webhook_requests_total', 'telegram_send_total'])
        ->and(array_diff_key($written, $catalogue))->toBe([], 'A metric is written that the endpoint never publishes: add its line to MetricCatalogue.')
        ->and($written)->toBe(array_intersect_key($catalogue, $written));
});

it('lists no metric that nothing writes', function (): void {
    expect(array_values(array_diff(array_keys(MetricCatalogue::all()), array_keys(LeakMetricWriters::scan()['written']))))->toBe([]);
});

it('runs the heartbeat every minute, on every server, and writes the time of the run', function (): void {
    Date::setTestNow('2026-12-24 09:30:00');
    $heartbeat = collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'scheduler:heartbeat');

    expect($heartbeat->expression)->toBe('* * * * *')
        ->and($heartbeat->onOneServer)->toBeFalse()
        ->and($heartbeat->environments)->toBe([])
        ->and($heartbeat->isDue(app()))->toBeTrue();

    $heartbeat->run(app());

    expect(app(BotMetrics::class))->toBeInstanceOf(ArrayBotMetrics::class)
        ->and(app(BotMetrics::class)->read('scheduler_heartbeat_timestamp'))->toBe(['_' => Date::now()->getTimestamp()]);
});
