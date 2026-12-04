<?php

namespace App\Console\Commands\Owner;

use App\Services\Owner\OwnerModeration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('owner:release {listing : The native number or the ULID} {--by= : Who decided} {--reason=released : Why}')]
#[Description('Release a held owner listing back to the status it had, or a rejected one back to a draft (WP-84).')]
class OwnerRelease extends Command
{
    use ResolvesOwnerListing;

    public function handle(OwnerModeration $moderation): int
    {
        $listing = $this->ownerListing((string) $this->argument('listing'));
        $by = trim((string) $this->option('by'));

        if ($listing === null || $by === '') {
            $this->error('Name an existing listing and --by.');

            return self::FAILURE;
        }

        try {
            $released = $moderation->release($listing, $by, (string) $this->option('reason'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Released {$released->id}: {$released->status->value}.");

        return self::SUCCESS;
    }
}
