<?php

use App\Jobs\Ads\SendMetaConversion;
use App\Models\AdClick;
use App\Models\User;
use App\Services\Ads\MetaConversions;
use App\Services\Ads\MetaEvent;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdFixtures;

/*
 * WP-63, "Tests" row 4 (DEC-122; decision 5): the one request to Meta's Conversions API byte for byte, what each answer
 * leads to, and the states in which nothing is sent. Meta is `Http::fake()`: any other address fails the test.
 */

const AD_META_URL = 'https://graph.facebook.com/v27.0/1000000000000001/events';

beforeEach(function (): void {
    Date::setTestNow('2026-12-24 10:00:00');
    AdFixtures::on();
    $this->user = User::factory()->telegram()->create(['telegram_user_id' => 7_700_112_233]);
});

/** A linked click with fixed values: clicked at 09:00, started at 09:30, first radar at 09:45 UTC. */
function adSentClick(array $overrides = []): AdClick
{
    return AdClick::factory()->create([
        'token' => 'tokenaaaaaaaaaaa', 'event_key' => 'eventkey00000001', 'fbclid' => 'IwAR0_Test-Click', 'ip' => '203.0.113.7',
        'user_agent' => 'Mozilla/5.0 (Linux; Android 16) "synthetic"/é', 'clicked_at' => '2026-12-24 09:00:00',
        'user_id' => test()->user->id, 'start_sent_at' => '2026-12-24 09:30:00', 'radar_sent_at' => '2026-12-24 09:45:00', ...$overrides,
    ]);
}

/** Runs the job at the given attempt without a queue, so its release and failure can be read. */
function adRunJob(int $clickId, MetaEvent $event = MetaEvent::Start, int $attempt = 1): SendMetaConversion
{
    $job = (new SendMetaConversion($clickId, $event))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    app()->call([$job, 'handle']);

    return $job;
}

/** Answers Meta's address, and no other, with the given answer. */
function adMetaAnswers(PromiseInterface|Closure $answer): void
{
    Http::fake(['graph.facebook.com/*' => $answer]);
}

it('sends exactly the tag, the address and the browser of the click', function (MetaEvent $event, string $data): void {
    $options = null;
    adMetaAnswers(function (Request $request, array $sent) use (&$options): PromiseInterface {
        $options = $sent;

        return Http::response(['events_received' => 1]);
    });

    $job = adRunJob(adSentClick()->id, $event);

    Http::assertSentCount(1);
    $request = Http::recorded()->first()[0];
    parse_str($request->body(), $fields);
    expect($request->method())->toBe('POST')
        ->and($request->url())->toBe(AD_META_URL)
        ->and($request->header('Content-Type'))->toBe(['application/x-www-form-urlencoded'])
        ->and($fields)->toBe(['access_token' => AdFixtures::accessToken(), 'data' => $data])
        ->and($request->body())->not->toContain('7700112233')
        ->and($request->body())->not->toContain('tokenaaaaaaaaaaa')
        ->and($request->hasHeader('Authorization'))->toBeFalse()
        ->and($options['timeout'])->toBe(5)
        ->and($options['allow_redirects'])->toBeFalse();
    $job->assertNotReleased();
    $job->assertNotFailed();
})->with([
    'the first start' => [MetaEvent::Start, '[{"event_name":"CompleteRegistration","event_time":1798104600,"event_id":"eventkey00000001-start","action_source":"chat","user_data":{"fbc":"fb.1.1798102800000.IwAR0_Test-Click","client_ip_address":"203.0.113.7","client_user_agent":"Mozilla/5.0 (Linux; Android 16) \"synthetic\"/\u00e9"}}]'],
    'the first radar' => [MetaEvent::Radar, '[{"event_name":"Lead","event_time":1798105500,"event_id":"eventkey00000001-radar","action_source":"chat","user_data":{"fbc":"fb.1.1798102800000.IwAR0_Test-Click","client_ip_address":"203.0.113.7","client_user_agent":"Mozilla/5.0 (Linux; Android 16) \"synthetic\"/\u00e9"}}]'],
]);

it('adds the test event code only when it is set', function (?string $code, array $fields): void {
    config(['meta_ads.test_event_code' => $code]);
    adMetaAnswers(Http::response());

    adRunJob(adSentClick()->id);

    parse_str(Http::recorded()->first()[0]->body(), $sent);
    expect(array_keys($sent))->toBe($fields)
        ->and($sent['test_event_code'] ?? null)->toBe($fields === ['access_token', 'data'] ? null : 'TEST12345');
})->with([
    'set' => ['TEST12345', ['access_token', 'data', 'test_event_code']],
    'unset' => [null, ['access_token', 'data']],
    'blank' => [' ', ['access_token', 'data']],
]);

it('leaves out a browser the click does not have', function (): void {
    adMetaAnswers(Http::response());

    adRunJob(adSentClick(['user_agent' => ''])->id);

    parse_str(Http::recorded()->first()[0]->body(), $sent);
    expect(json_decode($sent['data'], true)[0]['user_data'])->toBe(['fbc' => 'fb.1.1798102800000.IwAR0_Test-Click', 'client_ip_address' => '203.0.113.7']);
});

it('uses the configured version and pixel in the address', function (): void {
    config(['meta_ads.graph_version' => 'v28.0', 'meta_ads.pixel_id' => '2000000000000002']);
    adMetaAnswers(Http::response());

    adRunJob(adSentClick()->id);

    expect(Http::recorded()->first()[0]->url())->toBe('https://graph.facebook.com/v28.0/2000000000000002/events');
});

it('logs a refusal once with the click, the status and Meta\'s code, and does not retry', function (int $status, mixed $body, ?int $code): void {
    $lines = AdFixtures::logged();
    adMetaAnswers(Http::response($body, $status, $status === 302 ? ['Location' => 'https://graph.facebook.com/elsewhere'] : []));
    $click = adSentClick();

    $job = adRunJob($click->id);

    $job->assertNotReleased();
    $job->assertNotFailed();
    Http::assertSentCount(1);
    expect(AdFixtures::adLines($lines))->toBe([['warning', 'ads.meta.refused', ['click' => $click->id, 'status' => $status, 'code' => $code]]]);
})->with([
    'a bad token' => [401, ['error' => ['message' => 'Synthetic refusal of IwAR0_Test-Click', 'code' => 190]], 190],
    'a bad parameter' => [400, ['error' => ['code' => 100, 'error_user_msg' => '203.0.113.7']], 100],
    'too many requests' => [429, [], null],
    'a code that is text' => [400, ['error' => ['code' => 'IwAR0_Test-Click']], null],
    'no JSON' => [404, 'not json', null],
    'a redirect, never followed' => [302, '', null],
]);

it('asks again after 1, 5 and 30 minutes, then logs once and ends', function (Closure $answer, ?int $status, ?int $code = null): void {
    $lines = AdFixtures::logged();
    adMetaAnswers(fn (): mixed => $answer());
    $click = adSentClick();

    foreach ([1 => 60, 2 => 300, 3 => 1800] as $attempt => $delay) {
        $job = adRunJob($click->id, attempt: $attempt);
        $job->assertReleased($delay);
        $job->assertNotFailed();
    }

    expect(AdFixtures::adLines($lines))->toBe([]);

    $last = adRunJob($click->id, attempt: 4);
    $last->assertNotReleased();
    $last->assertNotFailed();
    expect(AdFixtures::adLines($lines))->toBe([$code === null
        ? ['warning', 'ads.meta.unreachable', ['click' => $click->id, 'status' => $status]]
        : ['warning', 'ads.meta.refused', ['click' => $click->id, 'status' => $status, 'code' => $code]]]);
})->with([
    'a server error' => [fn (): mixed => Http::response(['error' => ['code' => 1]], 500), 500],
    'a gateway timeout' => [fn (): mixed => Http::response('', 504), 504],
    'no connection or no answer in time' => [fn (): mixed => Http::failedConnection('cURL error 28: Operation timed out'), null],
    'a temporary code with a 4xx' => [fn (): mixed => Http::response(['error' => ['code' => 2]], 400), 400, 2],
    'a call limit with a 429' => [fn (): mixed => Http::response(['error' => ['code' => 4]], 429), 429, 4],
    'an unknown error with a 4xx' => [fn (): mixed => Http::response(['error' => ['code' => 1]], 400), 400, 1],
    'the call limit of the account' => [fn (): mixed => Http::response(['error' => ['code' => 17]], 400), 400, 17],
    'the call limit of the application' => [fn (): mixed => Http::response(['error' => ['code' => 341]], 400), 400, 341],
    'a temporary block' => [fn (): mixed => Http::response(['error' => ['code' => 368]], 403), 403, 368],
]);

it('sends four times at most through a real queue, with one event_id, and leaves no job behind', function (): void {
    config(['queue.default' => 'database']);
    adMetaAnswers(Http::response('', 503));
    $click = adSentClick();
    $work = fn (): mixed => $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true, '--sleep' => 0])->assertSuccessful();

    app(MetaConversions::class)->queue($click, MetaEvent::Start);
    $sent = [];

    foreach ([0, 59, 1, 299, 1, 1799, 1, 3600] as $seconds) {
        $this->travel($seconds)->seconds();
        $work();
        $sent[] = Http::recorded()->count();
    }

    $ids = Http::recorded()->map(function (array $pair): string {
        parse_str($pair[0]->body(), $fields);

        return json_decode($fields['data'], true)[0]['event_id'];
    })->unique()->values()->all();
    expect($sent)->toBe([1, 1, 2, 2, 3, 3, 4, 4])
        ->and($ids)->toBe(['eventkey00000001-start'])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('stops after a retry that Meta accepts, and logs nothing', function (mixed $body, int $status): void {
    $lines = AdFixtures::logged();
    Http::fake(['graph.facebook.com/*' => Http::sequence()->push($body, $status)->push(['events_received' => 1])]);
    $click = adSentClick();

    adRunJob($click->id)->assertReleased(60);
    adRunJob($click->id, attempt: 2)->assertNotReleased();

    Http::assertSentCount(2);
    expect(AdFixtures::adLines($lines))->toBe([]);
})->with([
    'after a server error' => ['', 500],
    'after a temporary code with a 4xx' => [['error' => ['code' => 2]], 400],
]);

it('ends without a call, a retry or a failure', function (Closure $change): void {
    adMetaAnswers(Http::response());
    $click = adSentClick();
    $change($click);

    $job = adRunJob($click->id);

    Http::assertNothingSent();
    $job->assertNotReleased();
    $job->assertNotFailed();
})->with([
    'the click purged' => [fn (AdClick $click): mixed => $click->delete()],
    'the user erased, his click with him' => [fn (AdClick $click): mixed => $click->user?->delete()],
    'the click past its seven days, not yet purged' => [fn (AdClick $click): mixed => $click->forceFill(['clicked_at' => now()->subDays(7)])->save()],
    'the event not claimed' => [fn (AdClick $click): mixed => $click->forceFill(['start_sent_at' => null])->save()],
    'the switch turned off' => [fn (): mixed => config(['meta_ads.enabled' => false])],
    'no pixel id' => [fn (): mixed => config(['meta_ads.pixel_id' => null])],
    'no access token' => [fn (): mixed => config(['meta_ads.access_token' => null])],
]);

it('carries the click\'s id and the event only', function (): void {
    $click = adSentClick();

    $payload = serialize(new SendMetaConversion($click->id, MetaEvent::Start));

    expect((new SendMetaConversion($click->id, MetaEvent::Start))->queue)->toBe('default')
        ->and($payload)->toContain('"clickId";i:'.$click->id.';', 'MetaEvent:Start');

    foreach (['IwAR0_Test-Click', '203.0.113.7', 'eventkey00000001', 'tokenaaaaaaaaaaa', 'Mozilla'] as $private) {
        expect($payload)->not->toContain($private);
    }
});
