<?php

namespace App\Services\Analytics;

use App\Enums\Analytics\ActionChannel;
use App\Exceptions\Analytics\EventNotForwarded;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * The events of the Mini App (`POST /events`, WP-47): an empty string (or a `null`, which the framework makes of
 * one) is an absent key; the event is recorded through `ActionLogger` on the channel `app`, and, when
 * `analytics.forward_to_posthog` is on and the row was written, forwarded through `ServerEvents` with the same
 * allow-listed properties; a failure of that forwarding raises `EventNotForwarded`, and the row stays. A server-only
 * name (`analytics.server_only`: `contact_disclosed`) is treated as unknown: nothing is stored or forwarded. Duplicates are stored twice — the log counts presses — and a client timestamp does
 * not exist: the row's time is the receipt time.
 */
final readonly class EventIngest
{
    public function __construct(private ActionLogger $logger, private ServerEvents $events) {}

    /**
     * @param  array<array-key, mixed>  $props
     * @return bool whether a row was written
     *
     * @throws EventNotForwarded when the row was written but its forwarding to PostHog failed
     */
    public function ingest(User $user, string $name, array $props): bool
    {
        if (in_array($name, ServerEvents::serverOnly(), true)) {
            return false;
        }

        /** @var array<string, mixed> $props */
        $props = self::withoutEmpty($props);

        if (! $this->logger->record($user, ActionChannel::App, $name, $props)) {
            return false;
        }

        try {
            if (Config::boolean('analytics.forward_to_posthog')) {
                $this->events->capture($user, $name, $props);
            }
        } catch (Throwable $failure) {
            throw new EventNotForwarded($failure);
        }

        return true;
    }

    /**
     * The properties without their empty strings and nulls, in nested objects too.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    private static function withoutEmpty(array $props): array
    {
        $kept = [];

        foreach ($props as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }

            $kept[$key] = is_array($value) ? self::withoutEmpty($value) : $value;
        }

        return $kept;
    }
}
