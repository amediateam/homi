<?php

namespace App\Console\Commands\Owner;

use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Services\Owner\OwnerRetention;
use App\Services\Privacy\SubjectKey;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The owner cabinet's retention (WP-84 part B; the executor `config/retention.php` names): purges the listings that
 * left the feed `owner.retention_days` ago, deletes the drafts and rejected listings unchanged for
 * `owner.drafts.max_age_days` and the deny-list entries `owner.denials.max_age_days` after their last hit
 * (`OwnerRetention`). Refuses to run while `ERASURE_SUBJECT_KEY` is unusable, since every purge writes a ledger entry.
 * Prints counts only. Scheduled daily at 04:45 in Tashkent on one server.
 */
#[Signature('owner:purge')]
#[Description('Purge owner listings that left the feed, stale drafts and old deny-list entries (WP-84).')]
class OwnerPurge extends Command
{
    public function handle(OwnerRetention $retention): int
    {
        try {
            SubjectKey::ensureUsable();
        } catch (ErasureKeyMissing $missing) {
            $this->components->error($missing->getMessage());

            return self::FAILURE;
        }

        $counts = $retention->run();
        $this->components->info(sprintf('%d owner listings purged, %d stale drafts deleted, %d deny-list entries deleted.', $counts['purged'], $counts['drafts'], $counts['denials']));

        if ($counts['failed'] > 0) {
            $this->components->error(trans_choice('{1} :count listing failed retention.|[2,*] :count listings failed retention.', $counts['failed']));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
