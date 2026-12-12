<?php

namespace App\Services\Parsing;

use App\Services\Search\SearchFilters;

/**
 * What `QueryParser` understood of a typed or spoken query (WP-55, BOT-054, BOT-055).
 *
 * - `filters`: the normalised filters of the review — the fields the model recognised and that passed the normaliser and
 *   the reference data, on the defaults of a new radar (deal `rent_long` when none was named, the city
 *   `bot.freetext.fallback_city` when none was recognised, `SearchFiltersNormaliser`'s defaults for the rest).
 * - `recognised`: the filter keys taken from the model's answer (the partial filter object); a defaulted deal or city
 *   is not among them.
 * - `dealDefaulted`: the phrase named no deal, so the review carries TXT-BOT-041's note (BR-BOT-053); only when
 *   `understood`.
 * - `unknownPlaces`: places the parser could not map — a city outside the supported ones, a district of another city —
 *   as written by the user, without links, phones or handles; TXT-BOT-042's note names them (BR-BOT-054).
 * - `understood`: at least one of deal, object type, place, rooms or budget was recognised; otherwise the bot answers
 *   TXT-BOT-043.
 */
final readonly class ParsedQuery
{
    /**
     * @param  list<string>  $recognised
     * @param  list<string>  $unknownPlaces
     */
    public function __construct(
        public SearchFilters $filters,
        public array $recognised,
        public bool $dealDefaulted,
        public array $unknownPlaces,
        public bool $understood,
    ) {}
}
