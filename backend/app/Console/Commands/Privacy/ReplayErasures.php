<?php

namespace App\Console\Commands\Privacy;

use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Owner\OwnerRetention;
use App\Services\Privacy\Erasers\SupportThreadEraser;
use App\Services\Privacy\ErasureLedger;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * `privacy:replay-erasures --since=<the dump's time>` (WP-47, added by the owner-cabinet plan): run on a restored
 * database before it serves traffic, it repeats every erasure the ledger's copy outside the database
 * (`ErasureLedger`) holds from that time on, oldest first, so no erasure made after the dump comes back with it.
 *
 * - kind `user`: only the latest entry of a subject counts (blocked, erased, unblocked and erased again leaves no
 *   block). The user whose subject hash (`SubjectKey`, over every user of the restored database) equals it, created
 *   before the entry's time, is erased again with source `replay` and the entry's block marks
 *   (`ErasureService::replay()`); when no such user exists (the subject signed up after the dump, or signed up again
 *   after the erasure and a later run of the replay meets him) its ledger row and block marks are put back
 *   (`ErasureService::restoreLedgerRow()`), so DEC-116 and DEC-125 hold after the restore (an entry written before
 *   DEC-125 carries no request block and no marks: the restored database's count);
 * - kind `owner_listing` (WP-84 part B), after the users: the owner listing whose ledger hash (`SubjectKey::hashValue()`
 *   of its ULID, over every listing of the restored database) equals it is deleted again (mode `delete`) or purged
 *   again (mode `purge`, also when the restored listing is still in the feed) by `OwnerRetention`; a listing the
 *   restored database does not hold is counted unchanged;
 * - another kind, or another mode of an owner listing, is not known: it is counted, named, and the command exits
 *   non-zero, so a restore procedure stops instead of serving an erasure it did not repeat.
 *
 * It fails closed on its input: an object that does not read (a truncated write, a missing field), one of another
 * `ERASURE_SUBJECT_KEY` (its key id differs: the key changed, so its hash matches nobody) and one whose signature is
 * missing or wrong (forged, or written by hand) are each counted and named by path, take no part in the replay, and
 * make the command exit non-zero. `--since` takes only ISO 8601 with an explicit offset (`2026-11-29T03:00:00Z`,
 * `2026-11-29T08:00:00+05:00`): a value without one, or a word, is refused, and the instant read is printed in UTC.
 *
 * A second run changes nothing and the replay writes no new object. Refused outside `local` and `testing` while
 * `ERASURE_SUBJECT_KEY` is unusable. Prints counts, paths and hash prefixes only.
 */
#[Signature('privacy:replay-erasures
    {--since= : The time of the restored dump, ISO 8601 with an explicit offset (2026-11-29T03:00:00Z); every erasure from then on is repeated}')]
#[Description('Repeat on a restored database the erasures made after its dump')]
class ReplayErasures extends Command
{
    /** ISO 8601 with an explicit offset: a date, `T`, the time to the minute or more, then `Z` or `±hh:mm`. */
    private const string SINCE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/';

    public function handle(ErasureLedger $ledger, ErasureService $erasure, OwnerRetention $owner, SupportThreadEraser $support): int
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

        $this->line('Replaying the erasures since '.$since->format('Y-m-d\TH:i:s.u\Z').' (UTC).');
        $read = $ledger->since($since);
        $entries = $read['entries'];
        $refused = count($read['unreadable']) + count($read['foreign']) + count($read['unsigned']);

        foreach ($read['unreadable'] as $path) {
            $this->components->error("Unreadable ledger object: {$path}");
        }

        foreach ($read['foreign'] as $path) {
            $this->components->error("Ledger object of another ERASURE_SUBJECT_KEY: {$path}");
        }

        foreach ($read['unsigned'] as $path) {
            $this->components->error("Unsigned or forged ledger object: {$path}");
        }

        $users = $entries === [] ? [] : self::usersByHash();
        $counts = ['replayed' => 0, 'restored' => 0, 'unchanged' => 0, 'unknown' => 0];
        $latest = [];
        $listingEntries = [];

        foreach ($entries as $entry) {
            if ($entry['kind'] === ErasureLedger::KIND_OWNER_LISTING && in_array($entry['mode'], [ErasureLedger::MODE_DELETE, ErasureLedger::MODE_PURGE], true)) {
                $listingEntries[] = $entry;

                continue;
            }

            if ($entry['kind'] !== ErasureLedger::KIND_USER) {
                $counts['unknown']++;
                $this->components->warn("No replay for an entry of kind {$entry['kind']} ({$entry['at']->toIso8601String()}).");

                continue;
            }

            $latest[$entry['hash']] = $entry;
        }

        $supportChats = $support->chatIdsByHash(array_fill_keys(array_keys($latest), true));

        foreach ($latest as $hash => $entry) {
            $user = isset($users[$hash]) ? User::query()->find($users[$hash]) : null;

            if ($user !== null && ($user->created_at === null || $user->created_at->lessThanOrEqualTo($entry['at']))) {
                $erasure->replay($user, $entry['blocked'], $entry['requests_blocked'], $entry['marks']);
                $counts['replayed']++;
                $this->line('Erased again: subject '.substr($hash, 0, 12).'.');

                continue;
            }

            if (isset($supportChats[$hash])) {
                $support->replay($supportChats[$hash], $entry['at']);
            }

            $counts[$erasure->restoreLedgerRow($hash, $entry['blocked'], $entry['at'], $entry['requests_blocked'], $entry['marks']) ? 'restored' : 'unchanged']++;
        }

        if ($listingEntries !== []) {
            $listings = self::listingsByHash();
            $again = 0;

            foreach ($listingEntries as $entry) {
                $id = $listings[$entry['hash']] ?? null;
                $done = $id !== null && ($entry['mode'] === ErasureLedger::MODE_DELETE ? $owner->deleteStale($id, replay: true) : $owner->purge($id, replay: true));
                $done ? $again++ : $counts['unchanged']++;
            }

            $this->line("Owner listings deleted or purged again: {$again}.");
        }

        $this->components->info(sprintf(
            '%d ledger entries since %s: %d users erased again, %d ledger rows put back, %d unchanged, %d of an unknown kind, %d objects refused.',
            count($entries), $since->toIso8601String(), $counts['replayed'], $counts['restored'], $counts['unchanged'], $counts['unknown'], $refused,
        ));

        return $counts['unknown'] > 0 || $refused > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function since(): ?CarbonImmutable
    {
        $value = $this->option('since');

        try {
            return is_string($value) && preg_match(self::SINCE, trim($value)) === 1 ? CarbonImmutable::parse(trim($value))->utc() : throw new InvalidArgumentException;
        } catch (Throwable) {
            $this->components->error('--since is required: the time of the restored dump, ISO 8601 with an explicit offset (2026-11-29T03:00:00Z or 2026-11-29T08:00:00+05:00).');

            return null;
        }
    }

    /**
     * The ledger hash of every owner listing of the database, to its id.
     *
     * @return array<string, string>
     */
    private static function listingsByHash(): array
    {
        $listings = [];

        OwnerListing::query()->select('id')->chunkById(1000, function ($chunk) use (&$listings): void {
            foreach ($chunk as $listing) {
                $listings[SubjectKey::hashValue($listing->id)] = $listing->id;
            }
        });

        return $listings;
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
