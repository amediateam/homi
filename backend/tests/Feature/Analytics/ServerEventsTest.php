<?php

use App\Jobs\Analytics\CapturePostHogEvents;
use App\Models\User;
use App\Services\Analytics\PostHogClient;
use App\Services\Analytics\ServerEvents;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * WP-47: `ServerEvents::capture()` queues one `CapturePostHogEvents` with the event as the log keeps it, made once,
 * and nothing while capture is unconfigured, for a name outside the catalogue or for a server-only name.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    config(['analytics.posthog.host' => 'https://eu.i.posthog.com', 'analytics.posthog.project_key' => 'phc_test_project_key']);
    $this->user = User::factory()->telegram()->create();
});

/** The one queued capture job. */
function queuedCapture(): CapturePostHogEvents
{
    $jobs = Queue::pushed(CapturePostHogEvents::class);
    expect($jobs)->toHaveCount(1);

    return $jobs->first();
}

it('queues the allow-listed properties with $lib, a UUIDv7, the receipt time and a request id, on queue default', function (): void {
    expect(app(ServerEvents::class)->capture($this->user, 'original_opened', ['listing_id' => 7, 'src' => 'video', 'text' => 'free text']))->toBeTrue();

    $job = queuedCapture();
    $event = $job->events[0];

    expect($job->userId)->toBe($this->user->id)
        ->and($job->queue)->toBe('default')
        ->and($job->tries)->toBe(5)
        ->and($job->backoff)->toBe([10, 60, 300, 900])
        ->and(Str::isUuid($job->requestId))->toBeTrue()
        ->and($event['event'])->toBe('original_opened')
        ->and($event['properties'])->toBe(['listing_id' => 7, 'src' => 'video', '$lib' => 'homi-server'])
        ->and(Str::isUuid($event['uuid']))->toBeTrue()
        ->and($event['uuid'][14])->toBe('7')
        ->and($event['timestamp'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/')
        ->and(json_encode($job))->not->toContain((string) $this->user->telegram_user_id);
});

it('adds the fingerprint of app_error and never its message or source', function (): void {
    app(ServerEvents::class)->capture($this->user, 'app_error', ['error' => ['kind' => 'boot', 'name' => 'Error', 'message' => 'secret text', 'source' => 'x.js']]);

    $properties = queuedCapture()->events[0]['properties'];

    expect($properties)->toBe([
        'error' => ['kind' => 'boot', 'name' => 'Error'],
        '$lib' => 'homi-server',
        'error_fingerprint' => substr(hash('sha256', 'boot|Error|secret text'), 0, 16),
    ]);
});

it('queues nothing for a server-only or unknown name, or while capture is not configured', function (string $name, array $config): void {
    config($config);

    expect(app(ServerEvents::class)->capture($this->user, $name, ['listing_id' => 7]))->toBeFalse();

    Queue::assertNothingPushed();
})->with([
    'contact_disclosed' => ['contact_disclosed', []],
    'no_access' => ['no_access', []],
    'an unknown name' => ['owner_unknown', []],
    'no host' => ['listing_shared', ['analytics.posthog.host' => '']],
    'no project key' => ['listing_shared', ['analytics.posthog.project_key' => ' ']],
]);

it('drops a job whose user no longer exists: nothing is sent', function (): void {
    Http::fake();
    app(ServerEvents::class)->capture($this->user, 'listing_shared', ['listing_id' => 7]);
    $job = queuedCapture();
    $this->user->delete();

    $job->handle(app(PostHogClient::class));

    Http::assertNothingSent();
});

it('sends the user\'s analytics_distinct_id when the job runs', function (): void {
    Http::fake(['eu.i.posthog.com/*' => Http::response(['results' => []])]);
    app(ServerEvents::class)->capture($this->user, 'listing_shared', ['listing_id' => 7]);

    queuedCapture()->handle(app(PostHogClient::class));

    Http::assertSent(fn (Request $request): bool => $request['batch'][0]['distinct_id'] === $this->user->analytics_distinct_id);
});
