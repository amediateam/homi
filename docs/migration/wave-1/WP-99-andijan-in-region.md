# WP-99 — the city of Andijan in a search of its region

Depends on: WP-97. Decision: DEC-156 ([record](../decisions/2026-12-26-andijan-in-region.md)).

## As built

- `filters.city_covers` (`backend/config/filters.php`) names the cities a region takes in: `andijan_region` → `andijan`.
  `App\Services\Search\SearchCities` is the only reader: `of()` gives the cities of a search, `reaching()` the searches
  that reach a city.
- It is asked by the search of HOMI's own listings (`NativeListingSource`, `NativeListingFilter`), so by the feed, the
  count, the map and the radars; by the owner's demand (`DemandEstimator`, `DemandMatcher`); and by the stub listings.
- A listing found through its region keeps what follows from its own city: the district names, the distance to the centre
  and the median.
- The API contract, the Mini App and the bot do not change: «Андижанская область целиком» now says what it does.

## What it does not reach

- The legacy driver filters on the old product's side, which does not have the region.
- The counts of `GET /cities` are zero on `native`. Whoever fills them counts a region with the cities it covers, or the
  number beside the region differs from its list.
- The `native` listing driver to come has to ask `SearchCities` too.

## Handoff — production track

Nothing to do: no migration, no key. The region appears with the `native` reference.
