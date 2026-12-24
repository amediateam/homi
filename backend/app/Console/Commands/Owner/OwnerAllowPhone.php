<?php

namespace App\Console\Commands\Owner;

use App\Models\OwnerListing;
use App\Services\Owner\OwnerModeration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * `owner:allow-phone`: the way back from a mistaken `owner:deny-phone`. It takes the number off the deny list and
 * publishes nothing: the listings with the number that are still withdrawn are named with the reason of each, for the
 * operator to bring back one by one with `owner:restore`, and so are the drafts the list rejected, which return with
 * `owner:release`. The number is named as in `owner:deny-phone`; a listing whose content is purged holds none any more,
 * so then only `--stdin` works.
 */
#[Signature('owner:allow-phone {listing? : The native number or the ULID whose owner number is allowed again} {--stdin : Read one phone number from standard input instead} {--reason= : Why} {--by= : Who decided}')]
#[Description('Take an owner number off the deny list and name the listings it withdrew.')]
class OwnerAllowPhone extends Command
{
    use NamesOwnerPhone;

    public function handle(OwnerModeration $moderation): int
    {
        $reason = trim((string) $this->option('reason'));
        $by = trim((string) $this->option('by'));

        if ($reason === '' || $by === '') {
            $this->error('Give --reason and --by.');

            return self::FAILURE;
        }

        [$key, $listingId] = $this->namedPhone();

        if ($key === null) {
            $this->error('No number to allow: name a listing with a confirmed number, or pass one on standard input.');

            return self::FAILURE;
        }

        try {
            ['withdrawn' => $withdrawn, 'rejected' => $rejected] = $moderation->allowPhone($key, $reason, $by, $listingId);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Allowed: the number is off the deny list.');

        if ($withdrawn->isNotEmpty()) {
            $this->warn('Still withdrawn, bring each back with owner:restore: '
                .$withdrawn->map(fn (OwnerListing $listing): string => "{$listing->number} ({$listing->withdraw_reason})")->implode(', ').'.');
        }

        if ($rejected->isNotEmpty()) {
            $this->warn('Drafts still rejected, return each with owner:release: '.$rejected->pluck('id')->implode(', ').'.');
        }

        return self::SUCCESS;
    }
}
