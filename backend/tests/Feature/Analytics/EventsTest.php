<?php

use App\Jobs\Analytics\CapturePostHogEvents;
use App\Models\ActionLogEntry;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

/*
 * WP-47: `POST /api/v1/events` for real. The answer is `204` at once and the row is written after it by `defer()`:
 * the test kernel runs the terminate step at the end of each test request, so a row is visible as soon as
 * `postJson()` returns, without `withoutDefer()`.
 */

/** A valid body per name of the catalogue, with the properties the Mini App sends. */
const EVENTS_BODIES = [
    'app_launch' => ['entry' => 'menu', 'ms' => 812, 'v' => 'b42', 'sdk' => 'ready', 'js' => '120', 'platform' => 'ios', 'tg' => '8.0'],
    'app_opened' => ['entry' => 'link', 'listing_id' => 100012, 'ms' => 900],
    'app_error' => ['v' => 'b42', 'error' => ['kind' => 'render', 'name' => 'TypeError', 'message' => 'x', 'source' => 'a.js', 'stage' => 'app', 'screen' => 'feed', 'tg' => '8.0', 'platform' => 'ios']],
    'follow_prompt_shown' => [],
    'follow_prompt_expired' => [],
    'follow_prompt_closed' => [],
    'narrow_step_shown' => [],
    'narrow_step_skipped' => [],
    'return_prompt_shown' => ['n' => 12, 'custom' => true],
    'return_prompt_expired' => ['custom' => false],
    'return_prompt_closed' => ['custom' => true],
    'feed_radar_shown' => ['custom' => false],
    'feed_radar_closed' => ['custom' => true],
    'home_screen_offered' => [],
    'home_screen_added' => [],
    'home_screen_closed' => [],
    'chat_access_declined' => [],
    'chat_access_allowed' => [],
    'listing_shared' => ['listing_id' => 100012, 'src' => 'header'],
    'share_prompt_shown' => ['listing_id' => 100012, 'src' => 'fav'],
    'share_prompt_expired' => ['listing_id' => 100012, 'src' => 'contact'],
    'share_prompt_closed' => ['listing_id' => 100012, 'src' => 'fav'],
    'original_copied' => ['listing_id' => 100012],
    'contact_write' => ['listing_id' => 100012],
    'original_opened' => ['listing_id' => 100012, 'src' => 'sources'],
    'contact_call' => ['listing_id' => 100012, 'via' => 'tel', 'src' => 'author'],
    'owner_place_set' => ['source' => 'locate'],
    'owner_place_autofill' => ['result' => 'reverted'],
    'owner_mascot_tap' => [],
    'owner_attention' => ['what' => 'coach', 'action' => 'shown'],
    'owner_limit_sheet' => ['where' => 'mine'],
    'owner_hint_opened' => ['field' => 'area_m2'],
    'owner_entry' => ['src' => 'news'],
    'landlord_share' => ['src' => 'elsewhere', 'to' => 'page'],
    'owner_info_opened' => ['listing_id' => 100012],
];

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->user = User::factory()->telegram()->create();
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
});

/**
 * The log lines written while the callback ran.
 *
 * @return list<array{level: string, message: string, context: array<array-key, mixed>}>
 */
function eventsLogLines(callable $run): array
{
    $lines = new ArrayObject;
    Log::listen(function (MessageLogged $entry) use ($lines): void {
        $lines[] = ['level' => $entry->level, 'message' => $entry->message, 'context' => $entry->context];
    });
    $run();

    return array_values($lines->getArrayCopy());
}

function configurePostHog(): void
{
    config(['analytics.posthog.host' => 'https://eu.i.posthog.com', 'analytics.posthog.project_key' => 'phc_test_project_key']);
}

it('answers 204 for every event of the catalogue and stores one row with its properties', function (string $name): void {
    $response = $this->postJson('/api/v1/events', ['name' => $name, 'props' => EVENTS_BODIES[$name]]);

    $response->assertNoContent();
    expect($response->getContent())->toBe('');

    $row = ActionLogEntry::query()->sole();
    $expected = EVENTS_BODIES[$name];
    unset($expected['error']['message'], $expected['error']['source']);

    expect([$row->user_id, $row->channel, $row->name])->toBe([$this->user->id, 'app', $name])
        ->and($row->props)->toEqual($expected);
})->with(array_keys(EVENTS_BODIES));

it('answers 204 and stores nothing for an unknown name, a server-only name or a name outside the pattern', function (string $name): void {
    $this->postJson('/api/v1/events', ['name' => $name, 'props' => ['listing_id' => 100012]])->assertNoContent();

    expect(ActionLogEntry::query()->count())->toBe(0);
})->with(['something_new', 'contact_disclosed', 'no_access', 'Not-A-Name', 'owner_unknown']);

it('treats an empty string as an absent key', function (): void {
    $this->postJson('/api/v1/events', ['name' => 'contact_call', 'props' => ['listing_id' => 7, 'via' => '', 'src' => 'text']])->assertNoContent();

    $props = ActionLogEntry::query()->sole()->props;
    ksort($props);

    expect($props)->toBe(['listing_id' => 7, 'src' => 'text']);
});

it('stores a duplicate twice: the log counts presses', function (): void {
    $this->postJson('/api/v1/events', ['name' => 'listing_shared', 'props' => ['listing_id' => 7]])->assertNoContent();
    $this->postJson('/api/v1/events', ['name' => 'listing_shared', 'props' => ['listing_id' => 7]])->assertNoContent();

    expect(ActionLogEntry::query()->count())->toBe(2);
});

it('answers 401 without a token, stores nothing and writes no error line', function (): void {
    app('auth')->forgetGuards();

    $lines = eventsLogLines(fn () => $this->postJson('/api/v1/events', ['name' => 'app_launch'])
        ->assertUnauthorized()->assertJsonPath('code', 'unauthenticated'));

    expect(ActionLogEntry::query()->count())->toBe(0)
        ->and(array_filter($lines, fn (array $line): bool => ! in_array($line['level'], ['debug', 'info'], true)))->toBe([]);
});

it('refuses a 9 KB body with 413 and stores nothing', function (): void {
    $this->postJson('/api/v1/events', ['name' => 'app_error', 'props' => ['error' => ['message' => str_repeat('x', 9 * 1024)]]])
        ->assertStatus(413)
        ->assertJsonPath('code', 'payload_too_large');

    expect(ActionLogEntry::query()->count())->toBe(0);
});

it('drops the 61st event of a minute with 204 and stores 60', function (): void {
    for ($i = 1; $i <= 61; $i++) {
        $this->postJson('/api/v1/events', ['name' => 'listing_shared', 'props' => ['listing_id' => $i]])->assertNoContent();
    }

    expect(ActionLogEntry::query()->count())->toBe(60)
        ->and(ActionLogEntry::query()->where('props->listing_id', 61)->exists())->toBeFalse();
});

it('queues a PostHog capture only while forwarding is on', function (bool $forward): void {
    Queue::fake();
    configurePostHog();
    config(['analytics.forward_to_posthog' => $forward]);

    $this->postJson('/api/v1/events', ['name' => 'listing_shared', 'props' => ['listing_id' => 7]])->assertNoContent();

    expect(ActionLogEntry::query()->count())->toBe(1);
    $forward ? Queue::assertPushed(CapturePostHogEvents::class, 1) : Queue::assertNothingPushed();
})->with(['on' => true, 'off' => false]);

it('queues no capture for an unknown event while forwarding is on', function (): void {
    Queue::fake();
    configurePostHog();
    config(['analytics.forward_to_posthog' => true]);

    $this->postJson('/api/v1/events', ['name' => 'something_new'])->assertNoContent();

    Queue::assertNothingPushed();
});

it('never stores or logs a property named source with #tgWebAppData=', function (): void {
    Queue::fake();
    configurePostHog();
    config(['analytics.forward_to_posthog' => true]);
    $launch = '#tgWebAppData=query_id%3DAAHtest%26user%3D%257B%2522id%2522%253A1%257D%26auth_date%3D1700000000%26hash%3Dabc';

    $lines = eventsLogLines(function () use ($launch): void {
        $this->postJson('/api/v1/events', ['name' => 'original_opened', 'props' => ['listing_id' => 7, 'src' => 'button', 'source' => 'https://app.homi.uz/'.$launch]])->assertNoContent();
        $this->postJson('/api/v1/events', ['name' => 'app_error', 'props' => ['error' => ['kind' => 'error', 'name' => 'Error', 'message' => $launch, 'source' => 'https://app.homi.uz/'.$launch, 'screen' => $launch]]])->assertNoContent();
    });

    $stored = DB::table('user_action_log')->pluck('props')->implode("\n");
    $queued = json_encode(Queue::pushedJobs());

    expect(ActionLogEntry::query()->count())->toBe(2)
        ->and($stored)->not->toContain('tgWebAppData')->not->toContain('auth_date')->not->toContain('query_id')
        ->and((string) $queued)->not->toContain('tgWebAppData')
        ->and(json_encode($lines))->not->toContain('tgWebAppData');
});

it('answers exactly as WP-11 with the native stubs on: 204 and nothing stored or queued', function (): void {
    Queue::fake();
    configurePostHog();
    config(['sources.native_stubs' => true, 'analytics.forward_to_posthog' => true]);

    $this->postJson('/api/v1/events', ['name' => 'listing_shared', 'props' => ['listing_id' => 7]])->assertNoContent();
    $this->postJson('/api/v1/events', ['name' => 7])->assertUnprocessable()->assertJsonValidationErrors('name');

    expect(ActionLogEntry::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('logs a failure after the deferred write, while deciding to forward, with the request id and the exception class only', function (): void {
    config(['analytics.forward_to_posthog' => 'not a boolean']);

    $lines = eventsLogLines(fn () => $this->postJson('/api/v1/events', ['name' => 'listing_shared', 'props' => ['listing_id' => 777321]], ['X-Request-Id' => 'req-wp47-0001'])
        ->assertNoContent());

    expect(ActionLogEntry::query()->count())->toBe(1)
        ->and($lines)->toHaveCount(1)
        ->and($lines[0]['level'])->toBe('error')
        ->and($lines[0]['message'])->toBe('A stored event was not forwarded to PostHog.')
        ->and($lines[0]['context'])->toBe(['request_id' => 'req-wp47-0001', 'exception' => InvalidArgumentException::class]);
});

it('caps the body by the server\'s Content-Length too, so a body PHP does not hand over cannot skip the cap', function (): void {
    $response = $this->call('POST', '/api/v1/events', ['name' => 'app_launch', 'props' => ['v' => str_repeat('a', 9000)]], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'multipart/form-data; boundary=----homi',
        'CONTENT_LENGTH' => '9300',
    ], '');

    $response->assertStatus(413)->assertJsonPath('code', 'payload_too_large');
    expect(ActionLogEntry::query()->count())->toBe(0);
});

it('logs a forwarding failure after a stored row apart from a write that stored nothing', function (): void {
    config(['analytics.forward_to_posthog' => true, 'queue.default' => 'events-broken', 'queue.connections.events-broken' => ['driver' => 'no-such-driver']]);
    configurePostHog();

    $lines = eventsLogLines(fn () => $this->postJson('/api/v1/events', ['name' => 'listing_shared', 'props' => ['listing_id' => 777321]], ['X-Request-Id' => 'req-wp47-0002'])
        ->assertNoContent());

    expect(ActionLogEntry::query()->count())->toBe(1)
        ->and($lines)->toHaveCount(1)
        ->and($lines[0]['level'])->toBe('error')
        ->and($lines[0]['message'])->toBe('A stored event was not forwarded to PostHog.')
        ->and($lines[0]['context'])->toBe(['request_id' => 'req-wp47-0002', 'exception' => InvalidArgumentException::class]);
});
