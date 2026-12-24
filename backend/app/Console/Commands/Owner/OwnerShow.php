<?php

namespace App\Console\Commands\Owner;

use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use App\Models\OwnerModerationAction;
use App\Services\Access\AccessGate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `owner:show`: what the operator needs to answer an owner who writes to support about his listing — its state, the hold
 * and the withdrawal with their reasons, the counts behind an automatic hold (`owner_check_results`) and every
 * moderation step (`owner_moderation_actions`). Read only. The phone, the author key, the true point and what the owner
 * wrote are never printed; `user:find <number>` gives the internal id of the owner.
 */
#[Signature('owner:show {listing : The native number or the ULID}')]
#[Description('Show the state of an owner listing, why it is held or withdrawn, and its moderation steps')]
class OwnerShow extends Command
{
    use ResolvesOwnerListing;

    public function handle(AccessGate $access): int
    {
        $listing = $this->ownerListing((string) $this->argument('listing'));

        if ($listing === null) {
            $this->error('There is no such owner listing.');

            return self::FAILURE;
        }

        $owner = $listing->user;
        $this->table(['Listing', $listing->id], [
            ['Number', $listing->number === null ? 'none' : (string) $listing->number],
            ['Status', $listing->status->value.($listing->reject_reason === null ? '' : " ({$listing->reject_reason->value})")],
            ['On hold', self::step($listing->held_at, $listing->hold_reason?->value)],
            ['Hold reminded', self::step($listing->hold_reminded_at)],
            ['Withdrawn', self::step($listing->withdrawn_at, $listing->withdraw_reason)],
            ['Created', self::step($listing->created_at)],
            ['Published', self::step($listing->published_at)],
            ['Left the feed', self::step($listing->left_feed_at)],
            ['Content purged', self::step($listing->purged_at)],
            ['Owner blocked', $owner !== null && $access->isBlocked($owner) ? 'yes' : 'no'],
        ]);

        $this->evidence($listing);
        $this->actions($listing);

        return self::SUCCESS;
    }

    private function evidence(OwnerListing $listing): void
    {
        $results = $listing->checkResults()->orderBy('id')->get();

        if ($results->isEmpty()) {
            $this->line('No evidence of an automatic hold.');

            return;
        }

        $this->table(['Evidence at (UTC)', 'Signal', 'Counts', 'Rules'], $results->map(fn (OwnerCheckResult $result): array => [
            $result->created_at->format('Y-m-d H:i'),
            $result->signal,
            collect($result->counts)->map(fn (int|float $count, string $name): string => "{$name} {$count}")->implode(', '),
            $result->rule_version,
        ])->all());
    }

    private function actions(OwnerListing $listing): void
    {
        $actions = OwnerModerationAction::query()->where('owner_listing_id', $listing->id)->orderBy('id')->get();

        if ($actions->isEmpty()) {
            $this->line('No moderation step.');

            return;
        }

        $this->table(['Step at (UTC)', 'Action', 'Reason', 'By', 'System user'], $actions->map(fn (OwnerModerationAction $action): array => [
            $action->created_at->format('Y-m-d H:i'), $action->action, $action->reason, $action->by, $action->system_user,
        ])->all());
    }

    private static function step(?CarbonImmutable $at, ?string $reason = null): string
    {
        return $at === null ? 'no' : $at->format('Y-m-d H:i').' UTC'.($reason === null ? '' : " ({$reason})");
    }
}
