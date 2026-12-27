<?php

namespace App\Console\Commands\Intake;

use App\Enums\IntakeEventStatus;
use App\Jobs\Intake\ProcessIntakeEvent;
use App\Models\IntakeEvent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('intake:process {--limit=1000} {--failed : Take the failed events again, after their cause is fixed} {--again= : Take the events skipped for this reason again, for example no_city}')]
#[Description('Queue the oldest intake events still waiting two minutes after receipt')]
final class ProcessIntake extends Command
{
    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (! is_int($limit) || $limit < 1) {
            $this->error('--limit must be a positive integer.');

            return self::FAILURE;
        }

        if ($this->option('failed') === true) {
            IntakeEvent::query()->where('status', IntakeEventStatus::Failed)
                ->update(['status' => IntakeEventStatus::Received, 'error' => null, 'processed_at' => null]);
        }

        // An event a newer one has replaced ends as stale, so nothing old comes back.
        $reason = $this->option('again');
        if (is_string($reason) && $reason !== '') {
            IntakeEvent::query()->where('status', IntakeEventStatus::Processed)->where('error', $reason)
                ->update(['status' => IntakeEventStatus::Received, 'error' => null, 'processed_at' => null]);
        }

        $ids = IntakeEvent::query()->where('status', IntakeEventStatus::Received)
            ->where('received_at', '<=', now()->subMinutes(2))->orderBy('received_at')->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            ProcessIntakeEvent::dispatch($id);
        }
        $this->info("Queued {$ids->count()} intake event(s).");

        return self::SUCCESS;
    }
}
