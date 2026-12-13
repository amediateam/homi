<?php

namespace App\Telegram\Analytics;

use App\Enums\Analytics\ActionChannel;
use App\Models\Radar;
use App\Models\User;
use App\Services\Analytics\ActionLogger;
use App\Services\Telegram\Metrics\BotMetrics;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One batch for the current update or job, including when a sync queue runs a job inside an update. */
#[Singleton]
final class BotEvents
{
    private ?int $owner = null;

    /** @var list<array{name: string, props: array<string, string>}> */
    private array $events = [];

    public function __construct(private readonly ActionLogger $logger, private readonly BotMetrics $metrics) {}

    /** @param Closure(): void $work */
    public function scope(User $user, Closure $work): void
    {
        $previousOwner = $this->owner;
        $previousEvents = $this->events;
        $this->owner = $user->id;
        $this->events = [];

        try {
            $work();
            $this->flush($user);
        } finally {
            $this->owner = $previousOwner;
            $this->events = $previousEvents;
        }
    }

    /** @param array<string, mixed> $props */
    public function add(User $user, string $name, array $props = []): void
    {
        if ($this->owner !== $user->id || ! str_starts_with($name, 'bot_')) {
            return;
        }

        $rules = Config::get('analytics.events.'.$name);

        if (! is_array($rules)) {
            return;
        }

        $clean = [];

        foreach ($props as $key => $value) {
            $rule = $rules[$key] ?? null;

            if (is_string($value) && is_array($rule) && ($rule['type'] ?? null) === 'enum'
                && is_array($rule['values'] ?? null) && in_array($value, $rule['values'], true)) {
                $clean[$key] = $value;
            }
        }

        $this->events[] = ['name' => $name, 'props' => $clean];
    }

    public function radar(User $user, string $event, Radar $radar, string $via): void
    {
        $this->add($user, $event, ['deal' => $radar->deal, 'mode' => $radar->mode->value, 'via' => $via]);
    }

    private function flush(User $user): void
    {
        if ($this->events === []) {
            return;
        }

        try {
            $written = DB::transaction(function () use ($user): ?int {
                // Erasure locks the same row. Either it clears the batch later or the user is already gone.
                $live = User::query()->whereKey($user->id)->sharedLock()->first();

                return $live === null ? null : $this->logger->recordMany($live, ActionChannel::Bot, $this->events);
            });

            if ($written !== null && $written !== count($this->events)) {
                $this->countFailure();
            }
        } catch (Throwable $failure) {
            try {
                Log::warning('bot.events.write_failed', ['exception_class' => $failure::class]);
            } catch (Throwable) {
                // Analytics and its diagnostics are both best effort.
            }

            $this->countFailure();
        }
    }

    private function countFailure(): void
    {
        try {
            $this->metrics->increment('bot_events_write_failed_total');
        } catch (Throwable) {
            // A metrics failure must not change the outcome of the update or job.
        }
    }
}
