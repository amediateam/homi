<?php

namespace App\Console\Commands\Owner;

use App\Services\Owner\OwnerModeration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('owner:withdraw {listing : The native number or the ULID} {--reason= : Why (up to 32 characters)} {--by= : Who decided}')]
#[Description('Withdraw an owner listing for good: out of the feed, into the owner\'s history (WP-84).')]
class OwnerWithdraw extends Command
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

        try {
            $moderation->withdraw($listing, $reason, $by);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Withdrew {$listing->id}.");

        return self::SUCCESS;
    }
}
