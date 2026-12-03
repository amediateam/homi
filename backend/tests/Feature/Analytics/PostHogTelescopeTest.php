<?php

use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\ClientRequestWatcher;

/*
 * WP-47 (follow-up of stage A2): Telescope's client request watcher keeps no PostHog request — a capture or a person
 * deletion carries a distinct id and event properties. `config/telescope.php` lists the hosts of
 * `analytics.posthog.host` and `api_host` in `ignore_hosts`, read when the configuration loads.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/** The watcher options `config/telescope.php` gives with the PostHog hosts of the moment. */
function clientWatcherOptions(?string $host, ?string $apiHost): array
{
    config(['analytics.posthog.host' => $host, 'analytics.posthog.api_host' => $apiHost]);

    return (require config_path('telescope.php'))['watchers'][ClientRequestWatcher::class];
}

it('lists the bare hosts of both PostHog addresses, and nothing for blank ones', function (): void {
    expect(clientWatcherOptions('https://eu.i.posthog.com/', 'https://eu.posthog.com')['ignore_hosts'])->toBe(['eu.i.posthog.com', 'eu.posthog.com'])
        ->and(clientWatcherOptions('', null)['ignore_hosts'])->toBe([])
        ->and(clientWatcherOptions('us.i.posthog.com', '')['ignore_hosts'])->toBe(['us.i.posthog.com']);
});

it('records no entry of a faked PostHog request, and still records another host', function (): void {
    config(['telescope.record_all' => true]);
    Event::forget(ResponseReceived::class);
    (new ClientRequestWatcher(clientWatcherOptions('https://eu.i.posthog.com', 'https://eu.posthog.com')))->register(app());
    Http::fake(['*' => Http::response(['persons_found' => 1], 202)]);
    Telescope::$entriesQueue = [];
    Telescope::startRecording();

    try {
        Http::post('https://eu.posthog.com/api/projects/4242/persons/bulk_delete', ['distinct_ids' => ['0192d6a1-7c3e-7b2a-9f10-3c5d7e9a1b2c']]);
        Http::post('https://eu.i.posthog.com/i/v1/analytics/events', ['batch' => []]);
        $posthog = count(Telescope::$entriesQueue);
        Http::post('https://other.example/hook', ['x' => 1]);
        $other = Telescope::$entriesQueue;
    } finally {
        Telescope::stopRecording();
        Telescope::$entriesQueue = [];
    }

    expect($posthog)->toBe(0)
        ->and($other)->toHaveCount(1)
        ->and($other[0]->type)->toBe(EntryType::CLIENT_REQUEST);
});

it('keeps no entry of a request to a PostHog host, failed requests included, even with TELESCOPE_RECORD_ALL', function (): void {
    config(['telescope.record_all' => true, 'analytics.posthog.host' => 'https://eu.i.posthog.com', 'analytics.posthog.api_host' => 'https://EU.posthog.com/']);
    $keeps = fn (IncomingEntry $entry): bool => collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry));
    $deletion = IncomingEntry::make(['uri' => 'https://eu.posthog.com/api/projects/4242/persons/bulk_delete', 'payload' => ['distinct_ids' => ['d-1']], 'response_status' => 202])->type(EntryType::CLIENT_REQUEST);
    $failed = IncomingEntry::make(['uri' => 'https://eu.i.posthog.com/i/v1/analytics/events', 'payload' => ['batch' => []]])->type(EntryType::CLIENT_REQUEST);
    $other = IncomingEntry::make(['uri' => 'https://other.example/hook', 'response_status' => 200])->type(EntryType::CLIENT_REQUEST);

    expect($keeps($deletion))->toBeFalse()
        ->and($keeps($failed))->toBeFalse()
        ->and($keeps($other))->toBeTrue();
});
