<?php

namespace App\Console\Commands\Privacy;

use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Models\User;
use App\Services\Privacy\ErasureLedger;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * `privacy:replay-erasures --since=<the dump's time>` (WP-47, added by the owner-cabinet plan): run on a restored
 * database before it serves traffic, it repeats every erasure the ledger's copy outside the database
 * (`ErasureLedger`) holds from that time on, oldest first, so no erasure made after the dump comes back with it.
 *
 * - kind `user`: only the latest entry of a subject counts (blocked, erased, unblocked and erased again leaves no
 *   block). The user whose subject hash (`SubjectKey`, over every user of the restored database) equals it, created
 *   before the entry's time, is erased again with source `replay` and the entry's block mark
 *   (`ErasureService::replay()`); when no such user exists (the subject signed up after the dump, or signed up again
 *   after the erasure and a later run of the replay meets him) its ledger row and block mark are put back
 *   (`ErasureService::restoreLedgerRow()`), so DEC-116 holds after the restore;
 * - another kind (WP-84's `owner_listing`) is not known yet: it is counted, named, and the command exits non-zero, so a
 *   restore procedure stops instead of serving an erasure it did not repeat.
 *
 * A second run changes nothing and the replay writes no new object. Refused outside `local` and `testing` while
 * `ERASURE_SUBJECT_KEY` is unusable. Prints counts and hash prefixes only.
 */
#[Signature('privacy:replay-erasures
    {--since= : The time of the restored dump (ISO 8601); every erasure from then on is repeated}')]
#[Description('Repeat on a restored database the erasures made after its dump')]
class ReplayErasures extends Command
{
    public function handle(ErasureLedger $ledger, ErasureService $erasure): int
    {
        $since = $this->since();

        if ($since === null) {
            return self::FAILURE;
        }

        try {
            SubjectKey::ensureUsable();
        } catch (ErasureKeyMissing $missing) {
            $this->components->error($missing->getMessage());

            return self::FAILURE;
        }

        $entries = $ledger->since($since);
        $users = $entries === [] ? [] : self::usersByHash();
        $counts = ['replayed' => 0, 'restored' => 0, 'unchanged' => 0, 'unknown' => 0];
        $latest = [];

        foreach ($entries as $entry) {
            if ($entry['kind'] !== ErasureLedger::KIND_USER) {
                $counts['unknown']++;
                $this->components->warn("No replay for an entry of kind {$entry['kind']} ({$entry['at']->toIso8601String()}).");

                continue;
            }

            $latest[$entry['hash']] = $entry;
        }

        foreach ($latest as $hash => $entry) {
            $user = isset($users[$hash]) ? User::query()->find($users[$hash]) : null;

            if ($user !== null && ($user->created_at === null || $user->created_at->lessThanOrEqualTo($entry['at']))) {
                $erasure->replay($user, $entry['blocked']);
                $counts['replayed']++;
                $this->line('Erased again: subject '.substr($hash, 0, 12).'.');

                continue;
            }

            $counts[$erasure->restoreLedgerRow($hash, $entry['blocked'], $entry['at']) ? 'restored' : 'unchanged']++;
        }

        $this->components->info(sprintf(
            '%d ledger entries since %s: %d users erased again, %d ledger rows put back, %d unchanged, %d of an unknown kind.',
            count($entries), $since->toIso8601String(), $counts['replayed'], $counts['restored'], $counts['unchanged'], $counts['unknown'],
        ));

        return $counts['unknown'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function since(): ?CarbonImmutable
    {
        $value = $this->option('since');

        try {
            return is_string($value) && trim($value) !== '' ? CarbonImmutable::parse($value)->utc() : throw new \InvalidArgumentException;
        } catch (Throwable) {
            $this->components->error('--since is required: the time of the restored dump, ISO 8601 (2026-11-29T03:00:00Z).');

            return null;
        }
    }

    /**
     * The subject hash of every user of the database, to its id.
     *
     * @return array<string, int>
     */
    private static function usersByHash(): array
    {
        $users = [];

        User::query()->select(['id', 'telegram_user_id'])->chunkById(1000, function ($chunk) use (&$users): void {
            foreach ($chunk as $user) {
                $users[SubjectKey::hash($user)] = (int) $user->id;
            }
        });

        return $users;
    }
}
