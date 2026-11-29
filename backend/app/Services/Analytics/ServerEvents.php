<?php

namespace App\Services\Analytics;

use App\Jobs\Analytics\CapturePostHogEvents;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * Server-side capture into the environment's own PostHog project (WP-47, DEC-47). `capture()` queues one
 * `CapturePostHogEvents` with the event as the action log keeps it (`ActionLogger::clean()`: the catalogue's
 * properties only, and `error_fingerprint` for `app_error`) plus `$lib = homi-server`. The event's UUIDv7, its
 * timestamp (now, the receipt time) and the request's `PostHog-Request-Id` are made here, once, and travel in the job,
 * so every retry sends the same ones. The job reads the user's `analytics_distinct_id` when it runs, never a Telegram
 * id. Nothing is queued for a name outside the catalogue, for a server-only name (`analytics.server_only`:
 * `contact_disclosed` never reaches PostHog), or while capture is not configured (`PostHogClient::canCapture()`).
 * Whether client events are forwarded at all is `analytics.forward_to_posthog`, read by `EventIngest`.
 */
final readonly class ServerEvents
{
    public function __construct(private ActionLogger $logger, private PostHogClient $client) {}

    /**
     * @param  array<string, mixed>  $props
     * @return bool whether a capture was queued
     */
    public function capture(User $user, string $name, array $props): bool
    {
        if (! $this->client->canCapture() || in_array($name, self::serverOnly(), true)) {
            return false;
        }

        $clean = $this->logger->clean($name, $props, $user);

        if ($clean === null) {
            return false;
        }

        $properties = $clean['props'] + ['$lib' => 'homi-server'];

        if ($clean['error_fingerprint'] !== null) {
            $properties['error_fingerprint'] = $clean['error_fingerprint'];
        }

        CapturePostHogEvents::dispatch((int) $user->getKey(), [[
            'event' => $name,
            'uuid' => Str::uuid7()->toString(),
            'timestamp' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'properties' => $properties,
        ]], Str::uuid()->toString());

        return true;
    }

    /** @return list<string> */
    public static function serverOnly(): array
    {
        $names = Config::get('analytics.server_only');

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }
}
