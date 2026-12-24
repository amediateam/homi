<?php

namespace App\Console\Commands\Owner;

use App\Enums\Access\AccessGrantState;
use App\Models\AccessGrant;
use App\Models\OwnerListing;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `owner:holds`: the owner listings that wait for an operator's decision, the oldest first. A hold waits without an end
 * (DEC-83) and an automatic one is reminded once, an operator's own never, so this list is the only place that shows
 * them all. A hold whose owner is blocked is marked: `owner:release` refuses it until `access:unblock`. Read only; no
 * phone, no author key and no user is printed.
 */
#[Signature('owner:holds')]
#[Description('List the owner listings on hold that wait for a decision')]
class OwnerHolds extends Command
{
    public function handle(): int
    {
        $held = OwnerListing::query()->whereOnHold()->orderBy('held_at')->orderBy('id')
            ->get(['id', 'user_id', 'number', 'hold_reason', 'held_at', 'hold_reminded_at']);

        if ($held->isEmpty()) {
            $this->info('No listing is on hold.');

            return self::SUCCESS;
        }

        $blocked = AccessGrant::query()->whereIn('user_id', $held->pluck('user_id')->unique()->all())
            ->where('state', AccessGrantState::Blocked)->pluck('user_id')->all();

        $this->table(['Listing', 'Reason', 'Since (UTC)', 'Reminded (UTC)', 'Owner blocked'], $held->map(fn (OwnerListing $listing): array => [
            (string) ($listing->number ?? $listing->id),
            $listing->hold_reason->value ?? 'unknown',
            $listing->held_at?->format('Y-m-d H:i') ?? '',
            $listing->hold_reminded_at?->format('Y-m-d H:i') ?? 'no',
            in_array($listing->user_id, $blocked, true) ? 'yes' : 'no',
        ])->all());
        $this->line("{$held->count()} on hold. Details: owner:show <listing>.");

        return self::SUCCESS;
    }
}
