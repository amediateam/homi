<?php

namespace App\Console\Commands\Owner;

use App\Enums\OwnerHoldReason;
use App\Services\Owner\OwnerModeration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('owner:hold {listing : The native number or the ULID} {--reason=moderator : moderator, check_agent, votes_agent, votes_fraud or votes_rented} {--by= : Who decided (an operator\'s Telegram id or name)}')]
#[Description('Hold an owner listing: out of the feed until an operator releases or withdraws it (WP-84).')]
class OwnerHold extends Command
{
    use ResolvesOwnerListing;

    public function handle(OwnerModeration $moderation): int
    {
        $listing = $this->ownerListing((string) $this->argument('listing'));
        $reason = OwnerHoldReason::tryFrom((string) $this->option('reason'));
        $by = trim((string) $this->option('by'));

        if ($listing === null || $reason === null || $by === '') {
            $this->error('Name an existing listing, a known --reason and --by.');

            return self::FAILURE;
        }

        $held = $moderation->hold($listing, $reason, $by);
        $this->info($held->held_at === null ? 'The listing cannot be held now.' : "Held {$held->id}.");

        return $held->held_at === null ? self::FAILURE : self::SUCCESS;
    }
}
