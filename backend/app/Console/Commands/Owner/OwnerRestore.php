<?php

namespace App\Console\Commands\Owner;

use App\Services\Owner\OwnerModeration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * `owner:restore` (WP-89, R30): the way back from a mistaken `owner:withdraw`, until the listing's content is purged
 * (`owner.retention_days` after the withdrawal). It asks before it acts; without a terminal the answer is no. A listing
 * that was on hold when it was withdrawn stays on hold: `owner:release` is a decision of its own. A number that
 * `delivery:withdraw` took down too is refused: that takedown is a decision this command does not lift.
 */
#[Signature('owner:restore {listing : The native number or the ULID} {--reason= : Why} {--by= : Who decided}')]
#[Description('Restore an owner listing withdrawn by mistake to the state it had, before its content is purged (WP-89).')]
class OwnerRestore extends Command
{
    use ResolvesOwnerListing;

    public function handle(OwnerModeration $moderation): int
    {
        $listing = $this->ownerListing((string) $this->argument('listing'));
        $reason = trim((string) $this->option('reason'));
        $by = trim((string) $this->option('by'));

        if ($listing === null || $reason === '' || $by === '') {
            $this->error('Name an existing listing, --reason and --by.');

            return self::FAILURE;
        }

        if (! $this->confirm("Restore the listing {$listing->id} (number ".($listing->number ?? 'none').')?')) {
            $this->warn('Nothing changed.');

            return self::FAILURE;
        }

        try {
            $restored = $moderation->restore($listing, $reason, $by);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Restored {$restored->id}: ".($restored->held_at === null ? $restored->status->value : 'still on hold, release it with owner:release').'.');

        return self::SUCCESS;
    }
}
