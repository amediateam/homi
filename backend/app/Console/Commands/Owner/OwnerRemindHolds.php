<?php

namespace App\Console\Commands\Owner;

use App\Enums\OwnerHoldReason;
use App\Events\Owner\OwnerHoldOverdue;
use App\Models\OwnerListing;
use App\Services\Owner\PersonalWrites;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The reminder of an automatic hold no operator decided (WP-84 part B, DEC-83): a listing held by the checks or the
 * votes longer than `owner.holds.remind_after_hours` and not reminded yet gets `hold_reminded_at` and one
 * `OwnerHoldOverdue` after the commit. An operator's own `moderator` hold is never reminded; a release clears the mark.
 * Scheduled hourly on one server.
 */
#[Signature('owner:remind-holds')]
#[Description('Remind the operators of automatic owner-listing holds that wait too long (WP-84).')]
class OwnerRemindHolds extends Command
{
    public function handle(): int
    {
        $reasons = [OwnerHoldReason::CheckAgent, OwnerHoldReason::VotesAgent, OwnerHoldReason::VotesFraud, OwnerHoldReason::VotesRented];
        $due = now()->subHours(Config::integer('owner.holds.remind_after_hours'));
        $reminded = 0;

        $ids = OwnerListing::query()->whereNotNull('held_at')->whereNull('hold_reminded_at')->whereNull('withdrawn_at')->whereIn('status', OwnerListing::COUNTED)
            ->where('held_at', '<=', $due)->whereIn('hold_reason', array_map(fn (OwnerHoldReason $r): string => $r->value, $reasons))
            ->pluck('id');

        foreach ($ids as $id) {
            $reminded += PersonalWrites::run(fn (): int => DB::transaction(function () use ($id, $due): int {
                $listing = OwnerListing::query()->whereKey($id)->whereNull('hold_reminded_at')->whereNotNull('held_at')->whereNull('withdrawn_at')->whereIn('status', OwnerListing::COUNTED)
                    ->where('held_at', '<=', $due)->lockForUpdate()->first();

                if ($listing === null || $listing->number === null || $listing->held_at === null || $listing->hold_reason === null) {
                    return 0;
                }

                $listing->forceFill(['hold_reminded_at' => now()])->save();
                [$number, $reason, $heldAt] = [$listing->number, $listing->hold_reason->value, $listing->held_at->toIso8601String()];
                DB::afterCommit(fn () => OwnerHoldOverdue::dispatch((string) $id, $number, $reason, $heldAt));

                return 1;
            }));
        }

        $this->info("Reminded {$reminded} hold(s).");

        return self::SUCCESS;
    }
}
