<?php

namespace App\Console\Commands\Votes;

use App\Enums\Personal\ReportReason;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Models\ListingVote;
use App\Models\OwnerListing;
use App\Models\VoteDecision;
use App\Services\Personal\VoteService;
use App\Telegram\DeepLinks\MiniAppUrl;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * `reports:list`: what users report about listings, for the operator to read. A `fraud` report of a legacy listing and
 * every `wrong_data` one change nothing for anybody else (`VoteService`), so nobody would see them without this list.
 * One row per listing number: its live reports by reason with the details of `wrong_data`, the distinct voters, the sum
 * of the weights, the first and the last time, whether HOMI took the listing down (the number itself or the survivor it
 * is merged into, as `TakedownListingSource::isTakenDown()` reads it), and a link that opens it in the Mini App.
 * Withdrawn votes are left out, and so are the votes of a crossing that an operator settled with a release
 * (`VoteService::settleListing()`). Votes that never crossed stay after a release: it settles nothing then (DEC-135).
 *
 * Read only: it hides nothing (DEC-112) and never prints a voter.
 */
#[Signature('reports:list
    {--days=7 : The reports of the last days, 1 to 365}
    {--reason= : Only this reason: rented, agent, wrong_data or fraud}
    {--min=1 : Only listings with at least this many distinct voters}')]
#[Description('List the live reports of users by listing, without the voters')]
class ListReports extends Command
{
    private const int MAX_DAYS = 365;

    public function handle(): int
    {
        $days = self::whole($this->option('days'));
        $min = self::whole($this->option('min'));
        $reason = $this->option('reason') === null ? null : ReportReason::tryFrom((string) $this->option('reason'));

        $error = match (true) {
            $days === null || $days > self::MAX_DAYS => '--days is a whole number from 1 to '.self::MAX_DAYS.'.',
            $min === null => '--min is a whole number of at least 1.',
            $reason === null && $this->option('reason') !== null => '--reason is one of: '.implode(', ', array_column(ReportReason::cases(), 'value')).'.',
            default => null,
        };

        if ($error !== null) {
            $this->components->error($error);

            return self::FAILURE;
        }

        $since = CarbonImmutable::now()->subDays((int) $days);
        $listings = self::live($since, $reason)->groupBy('listing_number')
            ->havingRaw('count(distinct user_id) >= ?', [$min])
            ->selectRaw('listing_number, count(distinct user_id) as voters, sum(weight) as weight, min(created_at) as first_at, max(created_at) as last_at')
            ->orderByDesc('voters')->orderByDesc('last_at')->orderBy('listing_number')->toBase()->get();

        if ($listings->isEmpty()) {
            $this->components->info("No report matches in the last {$days} days.");

            return self::SUCCESS;
        }

        $numbers = array_values($listings->map(fn (stdClass $row): int => (int) $row->listing_number)->all());
        $reports = self::live($since, $reason)->whereIn('listing_number', $numbers)->groupBy('listing_number', 'reason', 'detail')
            ->selectRaw('listing_number, reason, detail, count(*) as votes')->orderBy('reason')->orderBy('detail')->toBase()->get()->groupBy('listing_number');
        $down = self::takenDown($numbers);
        $held = OwnerListing::query()->whereIn('number', $numbers)->whereOnHold()->pluck('number')->all();

        $this->table(['Listing', 'Reports', 'Voters', 'Weight', 'First (UTC)', 'Last (UTC)', 'Taken down', 'Link'], $listings->map(function (stdClass $row) use ($reports, $down, $held): array {
            $number = (int) $row->listing_number;

            return [
                (string) $number,
                self::reasons($reports->get($number, collect())),
                (string) $row->voters,
                number_format((float) $row->weight, 2, '.', ''),
                CarbonImmutable::parse($row->first_at)->utc()->format('Y-m-d H:i'),
                CarbonImmutable::parse($row->last_at)->utc()->format('Y-m-d H:i'),
                match (true) {
                    in_array($number, $down, true) => 'yes',
                    in_array($number, $held, true) => 'on hold',
                    default => 'no',
                },
                MiniAppUrl::startApp("l_{$number}") ?? 'no bot name configured',
            ];
        })->all());

        return self::SUCCESS;
    }

    /**
     * The numbers that carry a takedown mark themselves or are merged into one that does.
     *
     * @param  list<int>  $numbers
     * @return list<int>
     */
    private static function takenDown(array $numbers): array
    {
        $survivors = ListingRef::query()->whereKey($numbers)->whereNotNull('merged_into')->pluck('merged_into', 'listing_number')->all();
        $marked = ListingMark::query()->whereKey([...$numbers, ...array_values($survivors)])->whereNotNull('taken_down_at')->pluck('listing_number')->all();

        return array_values(array_filter($numbers, fn (int $number): bool => array_intersect([$number, $survivors[$number] ?? $number], $marked) !== []));
    }

    /**
     * The votes that count: not withdrawn, and cast after the last release of their subject — the listing, or for `agent`
     * the author — as `VoteService::tally()` reads them.
     *
     * @return Builder<ListingVote>
     */
    private static function live(CarbonImmutable $since, ?ReportReason $reason): Builder
    {
        $released = VoteDecision::query()->where('outcome', VoteService::RELEASED)
            ->whereColumn('vote_decisions.reason', 'listing_votes.reason')
            ->whereColumn('vote_decisions.created_at', '>=', 'listing_votes.created_at')
            ->where(fn (Builder $subject): Builder => $subject
                ->where(fn (Builder $listing): Builder => $listing->where('subject_type', 'listing')
                    ->whereRaw('vote_decisions.subject = cast(listing_votes.listing_number as varchar(64))'))
                ->orWhere(fn (Builder $author): Builder => $author->where('subject_type', 'author')
                    ->whereColumn('vote_decisions.subject', 'listing_votes.author_key')));

        return ListingVote::query()->whereNull('withdrawn_at')->where('listing_votes.created_at', '>=', $since)
            ->when($reason !== null, fn (Builder $votes): Builder => $votes->where('listing_votes.reason', $reason?->value))
            ->whereNotExists($released);
    }

    /**
     * `fraud 2, wrong_data 3 (photos 1, price 2)`.
     *
     * @param  Collection<int, stdClass>  $rows
     */
    private static function reasons(Collection $rows): string
    {
        return $rows->groupBy('reason')->map(function (Collection $votes, string $reason): string {
            $details = $votes->whereNotNull('detail')->map(fn (stdClass $row): string => "{$row->detail} {$row->votes}")->implode(', ');

            return "{$reason} {$votes->sum('votes')}".($details === '' ? '' : " ({$details})");
        })->implode(', ');
    }

    private static function whole(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9]\d{0,8}$/D', $value) === 1 ? (int) $value : (is_int($value) && $value > 0 ? $value : null);
    }
}
