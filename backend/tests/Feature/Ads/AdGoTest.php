<?php

use App\Models\AdClick;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdFixtures;
use Tests\Support\EnvOverride;

/*
 * WP-63, "Tests" row 1 (DEC-122, DEC-123): each row of the case table of `GET /go/{code}`, its headers, the counter of
 * an address and what a recorded click holds.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-12-24 10:00:00');
    AdFixtures::on();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
});

/** Asserts an answer into the bot at exactly this address, with the headers of every answer and nothing else kept. */
function assertAdRedirect(TestResponse $response, string $location): void
{
    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe($location);
    assertAdGoHeaders($response);
}

/** `private` is Symfony's addition to a `Cache-Control` that names neither `public` nor `private`. */
function assertAdGoHeaders(TestResponse $response): void
{
    expect($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->has('Set-Cookie'))->toBeFalse()
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->getContent())->toBe('')
        ->and(app('session')->isStarted())->toBeFalse();
}

it('records a click of a campaign and passes its token to the bot', function (): void {
    $response = $this->get('/go/test_campaign?fbclid=IwAR0_Test-Click&utm_source=ig', ['User-Agent' => 'Mozilla/5.0 (synthetic phone)']);

    $click = AdClick::query()->sole();
    assertAdRedirect($response, 'https://t.me/homi_test_bot?start=go_test_campaign--c'.$click->token);
    expect($click->token)->toMatch('/^[a-z0-9]{16}$/')
        ->and($click->event_key)->toMatch('/^[a-z0-9]{16}$/')
        ->and($click->event_key)->not->toBe($click->token)
        ->and($click->only(['campaign', 'fbclid', 'ip', 'user_agent', 'user_id', 'start_sent_at', 'radar_sent_at']))->toBe([
            'campaign' => 'test_campaign', 'fbclid' => 'IwAR0_Test-Click', 'ip' => '203.0.113.10',
            'user_agent' => 'Mozilla/5.0 (synthetic phone)', 'user_id' => null, 'start_sent_at' => null, 'radar_sent_at' => null,
        ])
        ->and($click->clicked_at->toIso8601String())->toBe('2026-12-24T10:00:00+00:00');
    Http::assertNothingSent();
});

it('gives every click a row and a token of its own, the same tag included', function (): void {
    $first = $this->get('/go/test_campaign?fbclid=SameTag')->headers->get('Location');
    $second = $this->get('/go/test_campaign?fbclid=SameTag')->headers->get('Location');

    expect($first)->not->toBe($second)
        ->and(AdClick::query()->distinct()->count('token'))->toBe(2);
});

it('sends an unknown code to the bot without a payload and records nothing', function (string $code, bool $on): void {
    config(['meta_ads.enabled' => $on]);

    assertAdRedirect($this->get("/go/{$code}?fbclid=ValidTag"), 'https://t.me/homi_test_bot');
    expect(AdClick::query()->count())->toBe(0);
})->with([
    'not listed' => ['other_campaign'],
    'a listed code in capitals' => ['TEST_CAMPAIGN'],
    'a dash' => ['test-campaign'],
    'a click part typed by hand' => ['test_campaign--caaaaaaaaaaaaaaaa'],
    '64 characters' => [str_repeat('a', 64)],
])->with(['on' => [true], 'off' => [false]]);

it('takes no campaign that is not `[a-z0-9_]{1,32}`, even from the configuration', function (string $code): void {
    config(['meta_ads.campaigns' => [$code]]);

    assertAdRedirect($this->get("/go/{$code}?fbclid=ValidTag"), 'https://t.me/homi_test_bot');
    expect(AdClick::query()->count())->toBe(0);
})->with([
    'capitals' => ['Summer'],
    'a dash' => ['sum-mer'],
    '33 characters' => [str_repeat('a', 33)],
]);

it('keeps the longest payload within the 64 characters of Telegram', function (): void {
    $code = str_repeat('a', 32);
    config(['meta_ads.campaigns' => [$code]]);

    $location = (string) $this->get("/go/{$code}?fbclid=ValidTag")->headers->get('Location');
    $payload = explode('?start=', $location)[1];

    expect($payload)->toBe('go_'.$code.'--c'.AdClick::query()->sole()->token)
        ->and(strlen($payload))->toBe(54);
});

it('names the campaign without a click while Meta ads are off or a key is missing', function (array $config): void {
    config($config);

    assertAdRedirect($this->get('/go/test_campaign?fbclid=ValidTag'), 'https://t.me/homi_test_bot?start=go_test_campaign');
    expect(AdClick::query()->count())->toBe(0);
})->with([
    'the switch off' => [['meta_ads.enabled' => false]],
    'no pixel id' => [['meta_ads.pixel_id' => null]],
    'no access token' => [['meta_ads.access_token' => null]],
    'a blank access token' => [['meta_ads.access_token' => ' ']],
]);

it('names the campaign without a click for a missing or unusable fbclid', function (string $query): void {
    assertAdRedirect($this->get('/go/test_campaign'.$query), 'https://t.me/homi_test_bot?start=go_test_campaign');
    expect(AdClick::query()->count())->toBe(0);
})->with([
    'none' => [''],
    'empty' => ['?fbclid='],
    'a wrong character' => ['?fbclid=Valid.Tag'],
    'a space' => ['?fbclid=Valid%20Tag'],
    'a line break inside' => ['?fbclid=Valid%0ATag'],
    'a list' => ['?fbclid[]=ValidTag'],
    '501 characters' => ['?fbclid='.str_repeat('a', 501)],
    'another key' => ['?FBCLID=ValidTag'],
]);

it('records an fbclid without the blanks around it, which the framework trims from every query', function (): void {
    $this->get('/go/test_campaign?fbclid=ValidTag%0A')->assertStatus(302);

    expect(AdClick::query()->sole()->fbclid)->toBe('ValidTag');
});

it('names the campaign without a click for a HEAD request, which only checks the link', function (): void {
    assertAdRedirect($this->call('HEAD', '/go/test_campaign?fbclid=ValidTag'), 'https://t.me/homi_test_bot?start=go_test_campaign');
    expect(AdClick::query()->count())->toBe(0);
});

it('records an fbclid of 500 characters whole', function (): void {
    $this->get('/go/test_campaign?fbclid='.str_repeat('aB3_-', 100))->assertStatus(302);

    expect(AdClick::query()->sole()->fbclid)->toBe(str_repeat('aB3_-', 100));
});

it('cuts the browser to 512 characters, mends broken UTF-8 and stores a missing one as empty', function (string $sent, string $stored): void {
    $this->get('/go/test_campaign?fbclid=ValidTag', ['User-Agent' => $sent])->assertStatus(302);

    expect(AdClick::query()->sole()->user_agent)->toBe($stored);
})->with([
    '512 characters' => [str_repeat('я', 512), str_repeat('я', 512)],
    '513 characters' => [str_repeat('я', 513), str_repeat('я', 512)],
    'broken UTF-8' => ["Bad\xB1Agent", 'Bad?Agent'],
    'none' => ['', ''],
]);

it('answers 404 outside the route\'s constraint, without a cookie or a row', function (string $path): void {
    $response = $this->get($path)->assertNotFound();

    expect($response->headers->getCookies())->toBe([])
        ->and(AdClick::query()->count())->toBe(0);
})->with([
    '65 characters' => ['/go/'.str_repeat('a', 65).'?fbclid=ValidTag'],
    'a dot' => ['/go/test.campaign?fbclid=ValidTag'],
    'an encoded space' => ['/go/test%20campaign?fbclid=ValidTag'],
    'no code' => ['/go?fbclid=ValidTag'],
    'a second part' => ['/go/test_campaign/more?fbclid=ValidTag'],
]);

it('answers an empty 503 with the same headers while the bot has no usable name', function (?string $name): void {
    config(['brand.bot_username' => $name]);

    $response = $this->get('/go/test_campaign?fbclid=ValidTag')->assertStatus(503);

    assertAdGoHeaders($response);
    expect($response->headers->has('Location'))->toBeFalse()
        ->and(AdClick::query()->count())->toBe(0);
})->with(['unset' => [null], 'unusable' => ['evil.example/x']]);

it('never leaves t.me and the configured bot, whatever the query says', function (): void {
    $location = $this->get('/go/test_campaign?start=s_web&url=https://evil.example&next=//evil.example')->headers->get('Location');

    expect($location)->toBe('https://t.me/homi_test_bot?start=go_test_campaign');
});

it('runs behind no middleware of a group: no session, no cookie, no limiter', function (): void {
    $route = Route::getRoutes()->getByName('ads.go');

    expect($route)->toBeInstanceOf(RoutingRoute::class)
        ->and($route?->uri())->toBe('go/{code}')
        ->and($route?->gatherMiddleware())->toBe([]);
});

it('answers the 121st click of an address in a minute 302 without a row, and records the next minute again', function (): void {
    for ($click = 1; $click <= 120; $click++) {
        $this->get('/go/test_campaign?fbclid=ValidTag')->assertStatus(302);
    }

    expect(AdClick::query()->count())->toBe(120);

    assertAdRedirect($this->get('/go/test_campaign?fbclid=ValidTag'), 'https://t.me/homi_test_bot?start=go_test_campaign');
    expect(AdClick::query()->count())->toBe(120);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20']);
    $this->get('/go/test_campaign?fbclid=ValidTag');
    expect(AdClick::query()->where('ip', '198.51.100.20')->count())->toBe(1);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
    $this->travel(61)->seconds();
    $this->get('/go/test_campaign?fbclid=ValidTag');
    expect(AdClick::query()->where('ip', '203.0.113.10')->count())->toBe(121);
});

it('counts an IPv6 address by its /64 network', function (): void {
    foreach (range(1, 121) as $host) {
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:0:1::'.dechex($host)])->get('/go/test_campaign?fbclid=ValidTag')->assertStatus(302);
    }

    expect(AdClick::query()->count())->toBe(120);

    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:0:2::1'])->get('/go/test_campaign?fbclid=ValidTag');
    expect(AdClick::query()->where('ip', '2001:db8:0:2::1')->count())->toBe(1);
});

it('records 300 clicks a minute from all addresses together, and still opens the bot after them', function (): void {
    foreach (range(1, 301) as $click) {
        $last = $this->withServerVariables(['REMOTE_ADDR' => '198.51.'.intdiv($click, 100).'.'.($click % 100 + 1)])->get('/go/test_campaign?fbclid=ValidTag');
    }

    assertAdRedirect($last, 'https://t.me/homi_test_bot?start=go_test_campaign');
    expect(AdClick::query()->count())->toBe(300);

    $this->travel(61)->seconds();
    $this->get('/go/test_campaign?fbclid=ValidTag');
    expect(AdClick::query()->count())->toBe(301);
});

it('counts only a request that would be recorded', function (): void {
    for ($request = 1; $request <= 130; $request++) {
        $this->get(['/go/test_campaign', '/go/other_campaign?fbclid=ValidTag', '/go/test_campaign?fbclid=no.tag'][$request % 3])->assertStatus(302);
    }

    config(['meta_ads.enabled' => false]);
    for ($request = 1; $request <= 130; $request++) {
        $this->get('/go/test_campaign?fbclid=ValidTag')->assertStatus(302);
    }
    config(['meta_ads.enabled' => true]);

    $this->get('/go/test_campaign?fbclid=ValidTag');
    expect(AdClick::query()->count())->toBe(1);
});

it('records and counts the address that connected, not a forged X-Forwarded-For, while no proxy is trusted', function (): void {
    config(['trustedproxy.proxies' => null]);

    for ($click = 1; $click <= 121; $click++) {
        $this->get('/go/test_campaign?fbclid=ValidTag', ['X-Forwarded-For' => "198.51.100.{$click}"])->assertStatus(302);
    }

    expect(AdClick::query()->count())->toBe(120)
        ->and(AdClick::query()->distinct()->pluck('ip')->all())->toBe(['203.0.113.10']);
});

it('records the client behind a trusted proxy, an IPv6 address too', function (): void {
    config(['trustedproxy.proxies' => '203.0.113.10']);

    $this->get('/go/test_campaign?fbclid=ValidTag', ['X-Forwarded-For' => '2001:db8::5']);

    expect(AdClick::query()->sole()->ip)->toBe('2001:db8::5');
});

it('still opens the bot when the click cannot be stored', function (): void {
    $failed = AdFixtures::failQueries('insert into "ad_clicks"');

    assertAdRedirect($this->get('/go/test_campaign?fbclid=ValidTag'), 'https://t.me/homi_test_bot?start=go_test_campaign');
    expect($failed())->toBe(1)
        ->and(AdClick::query()->count())->toBe(0);
});

it('warns once an hour, without a value, that the switch is on and a key missing', function (): void {
    config(['meta_ads.access_token' => null]);
    $lines = AdFixtures::logged();
    $warning = ['warning', 'ads.meta.incomplete: META_ADS_ENABLED is on without META_PIXEL_ID or META_CAPI_ACCESS_TOKEN; Meta ads stay off.', []];

    $this->get('/go/test_campaign?fbclid=ValidTag');
    $this->get('/go/test_campaign?fbclid=ValidTag');
    $this->travel(59)->minutes();
    $this->get('/go/test_campaign?fbclid=ValidTag');
    expect(AdFixtures::adLines($lines))->toBe([$warning]);

    $this->travel(61)->seconds();
    $this->get('/go/test_campaign?fbclid=ValidTag');
    expect(AdFixtures::adLines($lines))->toBe([$warning, $warning]);
});

it('is off by default and reads the campaigns from a comma-separated list', function (?string $value, array $campaigns): void {
    $config = EnvOverride::with('META_ADS_ENABLED', null, fn (): array => EnvOverride::with('META_ADS_CAMPAIGNS', $value, fn (): array => require config_path('meta_ads.php')));

    expect($config['enabled'])->toBeFalse()
        ->and($config['campaigns'])->toBe($campaigns)
        ->and($config['retention_days'])->toBe(7);
})->with([
    'unset' => [null, []],
    'blank' => [' ', []],
    'two with spaces and an empty one' => [' meta1, winter_2026,,', ['meta1', 'winter_2026']],
]);
