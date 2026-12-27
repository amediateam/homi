<?php

namespace App\Jobs\Intake;

use App\Enums\IntakeEventStatus;
use App\Models\IntakeEvent;
use App\Services\Intake\ChannelListingWriter;
use App\Services\Intake\IntakeSignals;
use App\Services\Owner\PersonalWrites;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Config;
use Throwable;

final class ProcessIntakeEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 120, 600];

    public function __construct(public readonly string $eventId)
    {
        $this->onQueue(Config::string('intake.queue'));
    }

    public function handle(ChannelListingWriter $writer): void
    {
        $result = PersonalWrites::run(fn (): ?string => $writer->process($this->eventId));

        if ($result !== null) {
            $this->count(IntakeSignals::resultOf($result));
        }
    }

    public function failed(#[\SensitiveParameter] ?Throwable $exception): void
    {
        $failed = IntakeEvent::query()->whereKey($this->eventId)->where('status', IntakeEventStatus::Received)
            ->update([
                'status' => IntakeEventStatus::Failed,
                'error' => $exception === null ? null : $exception::class,
                'processed_at' => now(),
            ]);

        if ($failed > 0) {
            $this->count(IntakeEventStatus::Failed->value);
        }
    }

    /** Only after the commit: a transaction that is tried again would count twice. */
    private function count(string $result): void
    {
        app(BotMetrics::class)->increment('intake_events_total', ['result' => $result]);
    }
}
