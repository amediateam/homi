<?php

namespace App\Console\Commands\Sources;

use App\Enums\SourceDriver;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Listings\ListingNumber;
use App\Services\Sources\SourceConfig;
use App\Services\Sources\SourceSelector;
use App\Services\Sources\Stub\StubListingSource;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Forgets what a server stored about the listings of the stub catalogue (WP-48 part B; the steps WP-42 and WP-44 left
 * to the switch). While a listing method answered from the stubs, views, favourites, hidden listings, votes and bot
 * cards were stored under the catalogue's numbers, and legacy gives those numbers to real listings one day. Run it
 * once every listing feature has left the stubs for everybody, and again after a rollback to them.
 *
 * What it never deletes, a number at a time:
 *
 * - one of HOMI's own listings. The catalogue's native entries (`10000001` …) have numbers the owners' listings get on
 *   a server. A real one has its `owner_listings` row, its `listing_refs` row or, once erased, its takedown mark; a
 *   number with none of the three is the stub's alone. Where a real listing has the number, the rows stored under it
 *   stay, the stub's ones too: they cannot be told apart;
 * - a number legacy could own: one not above the highest legacy number `listing_refs` holds, which only an answer of
 *   legacy writes there;
 * - a takedown mark of `listing_marks`: an operator or an erasure set it.
 *
 * `listing_refs` is only read (the stub driver files nothing there). Left alone on purpose: `blocked_authors` (a block
 * needs an author key, which the stub files for no listing), and the listing numbers of `user_attributions` and
 * `support_threads`, which record where a user came from and what he wrote about, and hide or mark no listing.
 */
#[Signature('sources:forget-stub-listings
    {--force : Delete the rows; without it they are only counted}')]
#[Description('Count, or with --force delete, the rows stored about the listings of the stub catalogue')]
class ForgetStubListings extends Command
{
    /**
     * Every table where a read or write of a stub listing left its number, each with `listing_number`; `vote_decisions`
     * comes on top. The outbox goes before the ledger, the order `DatabaseRadarOutbox::drop()` locks them in.
     */
    private const array TABLES = [
        'favorites',
        'hidden_listings',
        'listing_views',
        'listing_votes',
        'listing_marks',
        'radar_outbox',
        'radar_deliveries',
        'bot_listing_messages',
    ];

    /**
     * The repeated entries of the first catalogue (WP-12), which had 5 listings in the default search and so reached
     * further than today's (WP-80 added entries to that search, and fewer repeats fill it).
     */
    private const int FIRST_REPEAT = 101001;

    private const int LAST_REPEAT = 101040;

    public function handle(SourceConfig $config, SourceSelector $selector, StubListingSource $stubs): int
    {
        $waiting = $this->stillOnStub($config, $selector);

        if ($waiting !== []) {
            $this->components->error('Nothing was done: these methods have not left the stubs for everybody: '.implode(', ', $waiting).'.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');

        [$counts, $owned, $legacy] = DB::transaction(function () use ($stubs, $force): array {
            [$numbers, $owned, $legacy] = $this->numbers($stubs);
            $counts = [];

            foreach ($this->rows($numbers) as $table => $rows) {
                $counts[$table] = $force ? $rows->delete() : $rows->count();
            }

            return [$counts, $owned, $legacy];
        });

        if ($owned !== []) {
            $this->components->warn('Left alone, HOMI has listings of its own there: '.implode(', ', $owned).'.');
        }

        if ($legacy !== []) {
            $this->components->warn('Left alone, legacy could own them: '.implode(', ', $legacy).'.');
        }

        $this->table(['Table', $force ? 'Deleted' : 'To delete'], array_map(null, array_keys($counts), array_values($counts)));

        if (! $force) {
            $this->components->info('Dry run: nothing was deleted. Run again with --force to delete.');

            return self::SUCCESS;
        }

        Log::notice('Rows of the stub listing catalogue deleted.', ['deleted' => $counts]);
        $this->components->info(array_sum($counts).' rows deleted.');

        return self::SUCCESS;
    }

    /**
     * The listing features that still answer everybody from the stubs, or from nothing: a `stub` default while stubs
     * are forbidden is not switched either.
     *
     * @return list<string>
     */
    private function stillOnStub(SourceConfig $config, SourceSelector $selector): array
    {
        $waiting = [];

        foreach ($config->features() as $feature) {
            if ($config->feature($feature)['capability'] !== 'listings') {
                continue;
            }

            try {
                if ($selector->driverFor($feature, null) === SourceDriver::Stub) {
                    $waiting[] = $feature;
                }
            } catch (SourceUnavailable) {
                $waiting[] = $feature;
            }
        }

        return $waiting;
    }

    /**
     * The exact numbers the stub driver ever answered, split into the ones to forget, the native ones HOMI's own
     * listings have and the ones legacy could own.
     *
     * @return array{0: list<int>, 1: list<int>, 2: list<int>}
     */
    private function numbers(StubListingSource $stubs): array
    {
        $all = array_values(array_unique([
            ...array_keys($stubs->entries()),
            ...array_keys(StubListingSource::MERGED),
            ...range(self::FIRST_REPEAT, self::LAST_REPEAT),
        ]));
        sort($all);

        $floor = ListingNumber::floor();
        $native = array_values(array_filter($all, fn (int $number): bool => ListingNumber::isNative($number)));
        $owned = array_values(array_intersect($native, $this->ownListings($native)));

        $highest = max(
            (int) DB::table('listing_refs')->where('listing_number', '<', $floor)->max('listing_number'),
            (int) DB::table('listing_refs')->where('merged_into', '<', $floor)->max('merged_into'),
        );
        $legacy = array_values(array_filter($all, fn (int $number): bool => ! ListingNumber::isNative($number) && $number <= $highest));

        return [array_values(array_diff($all, $owned, $legacy)), $owned, $legacy];
    }

    /**
     * The native numbers among these that are or were a listing of an owner of HOMI.
     *
     * @param  list<int>  $numbers
     * @return list<int>
     */
    private function ownListings(array $numbers): array
    {
        $found = [
            ...DB::table('owner_listings')->whereIn('number', $numbers)->pluck('number')->all(),
            ...DB::table('listing_refs')->whereIn('listing_number', $numbers)->pluck('listing_number')->all(),
            ...DB::table('listing_marks')->whereIn('listing_number', $numbers)->whereNotNull('taken_down_at')->pluck('listing_number')->all(),
        ];

        return array_values(array_unique(array_map(intval(...), $found)));
    }

    /**
     * The rows to forget, per table. A listing's vote decisions go with its votes: a `marked` one left behind would
     * keep a later listing of the same native number from ever crossing the `fraud` threshold.
     *
     * @param  list<int>  $numbers
     * @return array<string, Builder>
     */
    private function rows(array $numbers): array
    {
        $rows = [];

        foreach (self::TABLES as $table) {
            $rows[$table] = DB::table($table)->whereIn('listing_number', $numbers);
        }

        $rows['listing_marks']->whereNull('taken_down_at');
        $rows['vote_decisions'] = DB::table('vote_decisions')->where('subject_type', 'listing')
            ->whereIn('subject', array_map(strval(...), $numbers));

        return $rows;
    }
}
