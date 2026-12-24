<?php

namespace App\Listeners\Notices;

use App\Events\Listings\ContactQuotaExceeded;
use App\Jobs\Notices\SendContactQuotaAlert;
use App\Services\Notices\ModeratorRecipients;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An account passed the hard limit of contacts (DEC-138, "the account is marked for the operator"): it is counted, and
 * every moderator of `owner.moderator_ids` gets one message about it that day. Without moderators only the counter
 * moves, which has its alert. The flag on `access_grants` alone reaches nobody: in open mode without seats an account
 * has no row there.
 *
 * Synchronous, inside the request that asked for a contact: a failure is reported and never thrown, since
 * `ContactDisclosure` would take it for a failing store and refuse the contact.
 */
final readonly class AlertModeratorsOfContactQuota
{
    public function __construct(private ModeratorRecipients $recipients, private BotMetrics $metrics) {}

    public function handle(ContactQuotaExceeded $event): void
    {
        $this->metrics->increment('contact_quota_exceeded_total');

        try {
            $missing = 0;

            foreach ($this->recipients->resolve() as $moderator) {
                if ($moderator === null) {
                    $missing++;

                    continue;
                }

                SendContactQuotaAlert::dispatch($event->userId, $event->asked, $event->day, $moderator->id);
            }

            if ($missing > 0) {
                $this->metrics->increment('notice_moderator_unreachable_total', by: $missing);
                Log::warning('notices.moderators_unreachable', ['count' => $missing]);
            }
        } catch (Throwable $failure) {
            report($failure);
        }
    }
}
