<?php

namespace App\Services\Radar;

use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\ResolvedSource;
use App\Services\Sources\SourceContext;

/**
 * How the shared part of the previews of one `GET /radars?include=previews` is asked (`RadarPreviews`): the three
 * resolved drivers (feed, count, flow), the context without a user they are asked in, and whether the shared cache is
 * read and written (`cached`: false only when all three drivers are `stub` and a stub scenario is set; the context
 * carries the scenario only then). `userId` is the caller, whose minute of source calls a round spends
 * (`RadarSourceBudget`): the context names no user.
 */
final readonly class PreviewRound
{
    /**
     * @param  ResolvedSource<ListingSource>  $feed
     * @param  ResolvedSource<ListingSource>  $count
     * @param  ResolvedSource<ListingSource>  $flow
     */
    public function __construct(
        public ResolvedSource $feed,
        public ResolvedSource $count,
        public ResolvedSource $flow,
        public SourceContext $context,
        public bool $cached,
        public int $userId,
    ) {}

    /** The source calls of one round that count: those the stub does not answer. */
    public function cost(): int
    {
        return RadarSourceBudget::cost($this->feed->driver) + RadarSourceBudget::cost($this->count->driver) + RadarSourceBudget::cost($this->flow->driver);
    }
}
