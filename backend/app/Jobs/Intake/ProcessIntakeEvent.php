<?php

namespace App\Jobs\Intake;

use App\Enums\IntakeEventStatus;
use App\Models\IntakeEvent;
use App\Services\Intake\ChannelListingWriter;
use App\Services\Owner\PersonalWrites;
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
        PersonalWrites::run(fn () => $writer->process($this->eventId));
    }

    public function failed(#[\SensitiveParameter] ?Throwable $exception): void
    {
        IntakeEvent::query()->whereKey($this->eventId)->where('status', IntakeEventStatus::Received)
            ->update([
                'status' => IntakeEventStatus::Failed,
                'error' => $exception === null ? null : $exception::class,
                'processed_at' => now(),
            ]);
    }
}
