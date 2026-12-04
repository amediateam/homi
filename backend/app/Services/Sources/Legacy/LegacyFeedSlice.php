<?php

namespace App\Services\Sources\Legacy;

use App\Services\Sources\Data\ListingSummary;

/**
 * A legacy feed page as `LegacyListingSource::feedSlice()` read it (WP-86): the items, and for each one the state that
 * resumes the legacy stream right after it (`$after[$i]` belongs to `$items[$i]`), and the state after the slice, past
 * the excluded items it skipped. A `null` state means the stream has ended there.
 */
final readonly class LegacyFeedSlice
{
    /**
     * @param  list<ListingSummary>  $items
     * @param  list<LegacyFeedCursor|null>  $after
     */
    public function __construct(public array $items, public array $after, public ?LegacyFeedCursor $end) {}
}
