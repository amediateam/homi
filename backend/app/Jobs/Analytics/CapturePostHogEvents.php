<?php

namespace App\Jobs\Analytics;

use App\Models\User;
use App\Services\Analytics\PostHogClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Sends a user's events to PostHog (WP-47), queued by `ServerEvents`. Queue `default`, 5 tries, back-off 10 s, 60 s,
 * 300 s, 900 s: `PostHogUnavailable` (a connection failure, `404`, `408`, `429`, `5xx`) retries with the same event
 * uuids and `PostHog-Request-Id`, which the job carries unchanged. A refusal for good (`400`, `401`, `402`, `413`,
 * `415`, …) ends the job with one warning naming the count of events only.
 *
 * The job carries the user's internal id, never the model or a Telegram id, and reads the user when it runs: a user
 * who no longer exists (erased) drops the job and nothing is sent (`15` §3.6 row 9). The distinct id is the user's
 * `analytics_distinct_id`. While capture is not configured nothing is sent either.
 */
class CapturePostHogEvents implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public int $timeout = 30;

    /**
     * @param  non-empty-list<array{event: string, uuid: string, timestamp: string, properties: array<string, mixed>}>  $events
     */
    public function __construct(public readonly int $userId, public readonly array $events, public readonly string $requestId)
    {
        $this->onQueue('default');
    }

    public function handle(PostHogClient $client): void
    {
        $user = User::query()->find($this->userId);

        if (! $user instanceof User || ! $client->canCapture()) {
            return;
        }

        $batch = array_map(fn (array $event): array => [
            'event' => $event['event'],
            'uuid' => $event['uuid'],
            'distinct_id' => $user->analytics_distinct_id,
            'timestamp' => $event['timestamp'],
            'properties' => $event['properties'],
        ], $this->events);

        if (! $client->capture($batch, $this->requestId)) {
            Log::warning('PostHog refused a capture for good.', ['events' => count($batch)]);
        }
    }
}
