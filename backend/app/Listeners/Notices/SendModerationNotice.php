<?php

namespace App\Listeners\Notices;

use App\Enums\NoticeKind;
use App\Enums\OwnerHoldReason;
use App\Enums\OwnerListingStatus;
use App\Events\Owner\OwnerHoldOverdue;
use App\Events\Owner\OwnerListingEdited;
use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingPublished;
use App\Models\BotNotice;
use App\Models\OwnerListing;
use App\Services\Identity\QuietWindow;
use App\Services\Notices\ModerationNoticeRenderer;
use App\Services\Notices\ModeratorRecipients;
use App\Services\Notices\NoticeDispatcher;
use App\Services\Notices\RequestBurst;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final readonly class SendModerationNotice
{
    public function __construct(private ModeratorRecipients $recipients, private NoticeDispatcher $notices, private BotMetrics $metrics) {}

    public function handle(OwnerListingPublished|OwnerListingEdited|OwnerListingHeld|OwnerHoldOverdue $event): void
    {
        $at = now()->toImmutable();
        $hour = RequestBurst::hour($at);
        $occasion = $hour->format('YmdH');

        if ($event instanceof OwnerListingEdited || ($event instanceof OwnerListingPublished && $event->reason === 'resumed')) {
            $this->edited($event->listingId, $event->fields, $hour);

            return;
        }

        if ($event instanceof OwnerListingPublished) {
            $this->dispatch(
                NoticeKind::OwnerPublished,
                $event->listingId,
                $event->reason === 'released' ? 'r'.$at->setTimezone(QuietWindow::ZONE)->format('YmdHis') : $occasion,
            );
        } elseif ($event instanceof OwnerListingHeld && self::automatic($event->reason)) {
            $this->dispatch(NoticeKind::OwnerHeld, $event->listingId, $occasion);
        } elseif ($event instanceof OwnerHoldOverdue && self::automatic($event->holdReason)) {
            $this->dispatch(NoticeKind::OwnerHoldReminder, $event->listingId, CarbonImmutable::parse($event->heldAt)->utc()->format('YmdHis'));
        }
    }

    private static function automatic(string $reason): bool
    {
        return in_array(OwnerHoldReason::tryFrom($reason), [
            OwnerHoldReason::CheckAgent, OwnerHoldReason::VotesAgent, OwnerHoldReason::VotesFraud, OwnerHoldReason::VotesRented,
        ], true);
    }

    /** @param list<string> $fields */
    private function edited(string $listingId, array $fields, CarbonImmutable $hour): void
    {
        $groups = array_intersect(ModerationNoticeRenderer::EDIT_GROUPS, $fields);
        if ($groups === [] || ! OwnerListing::query()->whereKey($listingId)->where('status', OwnerListingStatus::Active)
            ->whereNull(['held_at', 'withdrawn_at', 'purged_at'])->exists()) {
            return;
        }

        [$occasion, $at] = Cache::lock(ModerationNoticeRenderer::editLock($listingId), 10)->block(5, function () use ($listingId, $groups, $hour): array {
            $occasion = $hour->format('YmdH');
            $claimed = BotNotice::query()->where('kind', NoticeKind::OwnerEdited)->where('subject', $listingId)->where('occasion', $occasion)->exists();
            $at = $claimed ? $hour->addHour() : null;
            $occasion = $at?->format('YmdH') ?? $occasion;
            $key = ModerationNoticeRenderer::editKey($listingId, $occasion);
            Cache::put($key, array_values(array_unique([...Cache::array($key, []), ...$groups])), now()->addHours(3));

            return [$occasion, $at];
        });

        $this->dispatch(NoticeKind::OwnerEdited, $listingId, $occasion, $at);
    }

    private function dispatch(NoticeKind $kind, string $listingId, string $occasion, ?CarbonImmutable $at = null): void
    {
        $missing = 0;

        foreach ($this->recipients->resolve() as $user) {
            if ($user === null) {
                $missing++;

                continue;
            }

            $this->notices->dispatch($kind, $listingId, $user->id, $occasion, $at);
        }

        if ($missing > 0) {
            $this->metrics->increment('notice_moderator_unreachable_total', by: $missing);
            Log::warning('notices.moderators_unreachable', ['count' => $missing]);
        }
    }
}
