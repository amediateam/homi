<?php

namespace App\Services\Analytics;

use App\Exceptions\Analytics\PostHogUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

/**
 * HOMI's PostHog project over Laravel's HTTP client (WP-47; no SDK, `25` §10), from the PostHog documentation read on
 * 2026-11-29 (`posthog.com/docs/api/capture-v1`, `/docs/api`, `/docs/privacy/data-storage`, `/docs/api/scopes`):
 *
 * - capture: `POST <host>/i/v1/analytics/events` on the ingestion host with `Authorization: Bearer <project key>`,
 *   body `{created_at, batch: [{event, uuid, distinct_id, timestamp, properties}]}`. Each event carries a UUIDv7 made
 *   once by `ServerEvents`, and the request a `PostHog-Request-Id` made once too: the documentation says to send both
 *   unchanged on a retry, and PostHog keeps the first event of a uuid within one request. `404`, `408`, `429`, `5xx`
 *   and a connection failure raise `PostHogUnavailable` (retry); `400`, `401`, `402`, `413`, `415` and any other answer
 *   are final. The per-event `results` of a `200` are not read: an event PostHog answers `retry` or `drop` inside a
 *   `200` is not sent again (the documentation names those states but not their handling).
 * - person deletion: `POST <api host>/api/projects/<project id>/persons/bulk_delete` on the private API host with the
 *   personal key (`phx_…`, scope `person:write`), body `{distinct_ids: [id], delete_events: true, delete_recordings:
 *   true}`; PostHog answers `202` with `persons_found` and `deletion_errors` and deletes asynchronously. No person
 *   lookup is needed and a missing person is `persons_found: 0`, which counts as done. A connection failure, `408`,
 *   `429`, `5xx` or a non-empty `deletion_errors` is `retry`; a `404` names a wrong project or path (the person is not
 *   in the address), so it is `refused` with every other answer.
 *
 * Unconfigured — the host or the project key blank for capture; the private host, the project id or the personal key
 * blank for deletion — nothing is sent. Nothing here logs: no key, no body and no answer reaches a log or an
 * exception message.
 */
final class PostHogClient
{
    /** The answers after which the documentation says to retry, besides every `5xx`. */
    private const array RETRY = [404, 408, 429];

    public function canCapture(): bool
    {
        return self::setting('host') !== '' && self::setting('project_key') !== '';
    }

    public function canDelete(): bool
    {
        return self::setting('api_host') !== '' && self::setting('project_id') !== '' && self::setting('personal_api_key') !== '';
    }

    /**
     * Sends a batch of events. `false` when PostHog refused it for good, or capture is not configured.
     *
     * @param  non-empty-list<array{event: string, uuid: string, distinct_id: string, timestamp: string, properties: array<string, mixed>}>  $events
     *
     * @throws PostHogUnavailable when the same request may be sent again later
     */
    public function capture(array $events, string $requestId): bool
    {
        if (! $this->canCapture()) {
            return false;
        }

        $body = ['created_at' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'batch' => $events];

        try {
            $response = $this->http(self::setting('project_key'))
                ->withHeaders(['PostHog-Request-Id' => $requestId])
                ->post(self::setting('host').'/i/v1/analytics/events', $body);
        } catch (ConnectionException) {
            throw PostHogUnavailable::connection();
        }

        if ($response->successful()) {
            return true;
        }

        if (self::retryable($response)) {
            throw PostHogUnavailable::status($response->status());
        }

        return false;
    }

    /** Deletes the person of the distinct id with its events and recordings; "not found" counts as done. */
    public function deletePerson(string $distinctId): DeletionResult
    {
        if (! $this->canDelete()) {
            return new DeletionResult(DeletionResult::SKIPPED_NOT_CONFIGURED);
        }

        $url = self::setting('api_host').'/api/projects/'.rawurlencode(self::setting('project_id')).'/persons/bulk_delete';

        try {
            $response = $this->http(self::setting('personal_api_key'))->post($url, [
                'distinct_ids' => [$distinctId],
                'delete_events' => true,
                'delete_recordings' => true,
            ]);
        } catch (ConnectionException) {
            return new DeletionResult(DeletionResult::RETRY);
        }

        $status = $response->status();

        if (! $response->successful()) {
            return new DeletionResult(self::retryable($response) && $status !== 404 ? DeletionResult::RETRY : DeletionResult::REFUSED, $status);
        }

        $errors = $response->json('deletion_errors');

        if (! in_array($errors, [null, [], 0], true)) {
            return new DeletionResult(DeletionResult::RETRY, $status);
        }

        $found = $response->json('persons_found');

        return new DeletionResult(is_int($found) && $found === 0 ? DeletionResult::NOT_FOUND : DeletionResult::DELETED, $status);
    }

    private function http(#[\SensitiveParameter] string $key): PendingRequest
    {
        return Http::withToken($key)
            ->acceptJson()
            ->asJson()
            ->timeout(max(1, Config::integer('analytics.posthog.timeout', 5)));
    }

    private static function retryable(Response $response): bool
    {
        return $response->serverError() || in_array($response->status(), self::RETRY, true);
    }

    /** A setting of `analytics.posthog`, trimmed, without a trailing slash on a host; `''` when it is not a string. */
    private static function setting(string $key): string
    {
        $value = Config::get("analytics.posthog.{$key}");

        return is_string($value) || is_int($value) ? rtrim(trim((string) $value), '/') : '';
    }
}
