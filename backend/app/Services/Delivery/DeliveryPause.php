<?php

namespace App\Services\Delivery;

use Illuminate\Support\Facades\Cache;

/**
 * The incident pause of the bot's paced sends (WP-57). The state stays in the cache on purpose: the pacer asks it before
 * every message, and a read of the database there would slow every send. So `cache:clear` or a flush of Redis lifts the
 * pause without a trace; `delivery:pause` writes the operator audit, and the gauge `delivery_paused_seconds` shows it.
 *
 * `KEY` holds nothing but `true`: a release from before `START` existed reads it with `=== true`, and a rollback in the
 * middle of a pause must not start the sends again. Who paused and when stand beside it, for people only.
 */
final class DeliveryPause
{
    public const string KEY = 'delivery:paused';

    public const string START = 'delivery:paused:start';

    public function isOn(): bool
    {
        return Cache::get(self::KEY, false) === true;
    }

    /** Pauses the sends; a pause that is on already keeps its start and its operator. */
    public function on(?string $by = null): void
    {
        $running = $this->isOn() && $this->startedAt() !== null;
        Cache::forever(self::KEY, true);

        if (! $running) {
            Cache::forever(self::START, ['at' => now()->getTimestamp(), 'by' => $by]);
        }
    }

    public function off(): void
    {
        Cache::forget(self::KEY);
        Cache::forget(self::START);
    }

    /** The Unix time of the start, or null while the sends are not paused and for a pause without a recorded start. */
    public function startedAt(): ?int
    {
        $at = $this->start()['at'] ?? null;

        return is_int($at) ? $at : null;
    }

    /** The operator who paused the sends, or null when nobody is recorded. */
    public function startedBy(): ?string
    {
        $by = $this->start()['by'] ?? null;

        return is_string($by) && $by !== '' ? $by : null;
    }

    /** The seconds of the pause for the gauge: 0 while the sends are not paused, -1 when its start is not recorded. */
    public function seconds(): int
    {
        if (! $this->isOn()) {
            return 0;
        }

        $at = $this->startedAt();

        return $at === null ? -1 : max(0, now()->getTimestamp() - $at);
    }

    /** @return array<array-key, mixed> what is recorded beside a pause that is on */
    private function start(): array
    {
        $start = $this->isOn() ? Cache::get(self::START) : null;

        return is_array($start) ? $start : [];
    }
}
