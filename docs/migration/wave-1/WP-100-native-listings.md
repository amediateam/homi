# WP-100 — the `native` listing driver

Depends on: WP-86, WP-96, WP-99. Decisions: DEC-154, DEC-156. Next: the landing on `native` (WP-101), the intake of
`telegram.uz`.

HOMI's listing methods know two drivers, `stub` and `legacy`. DEC-154 takes nothing more from the old product, so on a
server without `legacy` the owner listings HOMI already has are invisible. This package adds the third driver. Its content
today is the owner listings; the listings of Telegram channels join it when the intake is built.

## Decided by the lead

- **L1. One class more.** `App\Services\Sources\Native\NativeListingDriver` implements `ListingSource` over
  `App\Services\Listings\Native\NativeListingSource`, bound as `native` of the capability `listings` in
  `config/sources.php`. `SourceManager` wraps it like any driver (`TakedownListingSource`, `MeteredListingSource`) and never
  in `OwnerListingMerge`, which would show the owner listings twice. No default changes: `stub` stays everywhere.
- **L2. The cursor is `MergeCursor`** (`m1.`) with the legacy state `null`. A cursor the mixed feed gave continues at its
  native position, whatever its legacy state. A cursor of the legacy stream alone (`l1.`), one of another sort, one whose
  native stream has ended and any other text end the list quietly: no items, no next cursor.
- **L3. The feed.** The candidates in the order of the sort, after the cursor's position, `limit` of them; a next cursor
  only while an item is left. The reading "candidates after a position, each with its key" moves from `OwnerListingMerge`
  into `NativeListingSource`, and both use it. The mixed feed answers exactly as before.
  The position is the sort value of the last item, as in the mixed feed: a listing whose price changes between two pages
  can show twice or be missed. No snapshot is kept for it.
- **L4. The map** has all matches in `total` and those with a shown point in `with_point`; it is not cut. The mixed map
  keeps its own sums.
- **L5. The flow** is the matches of the last 7 days, `days` 7, no options.
- **L6. A number below the floor of HOMI's own numbers** is not found in every method that takes one, and absent from
  `previews()`. For HOMI's own number `hasContact()` is false, `authorPhoneLabel()` null, `contact()` throws
  `ContactUnavailable` and `translation()` `SourceNotFound`, as in the merge: `ContactService` and `TranslationService`
  answer HOMI's numbers before they ask a source.
- **L7. The counts of `GET /cities`** on `native` are the listed owner listings by city, as long-term rent; the other two
  deals are zero. A region counts the cities it covers (DEC-156), so the number equals the search of the whole region
  (up to the 1 000 rows a search reads; the counts have no such limit).
  While `owner.public` is off every count is zero. Typical prices stay empty and `has_median` false: HOMI has no medians of
  its own yet.
- **L8. The welcome counters** sum the cities of the reference. A city that another one of the list covers is left out, or
  Andijan counts twice (a mistake of WP-99, invisible while `native` is off).
- **L9. `legacy` is asked about only where it is used.** `security:check` wants `LEGACY_SERVICE_KEY`, and `launch:check`
  runs `legacy:ping`, only while a feature of the capabilities `reference` or `listings` names `legacy`: by its default for
  this environment, or by its stored rule (everyone, share or a user). A rule that cannot be read counts as a use. The
  names cover every driver that can answer, because `SourceSelector` never replaces an unusable driver by `legacy` unless
  the default names it. The landing reads public files and needs no key.
- **L10. The radar budget stays** as it is: a native search costs one call. It reads up to 1 000 rows, so the limit of a
  user's minute protects HOMI's own database too.

## Not here

- The server defaults: `sources:check` fails with `SOURCES_ALLOW_STUB=false` while a default is `stub`. They change in a
  pull request of their own, once `native` is meant to answer.
- The landing (WP-101): without `legacy` and stubs both its methods answer 503, which the page shows as missing numbers.
- Pointers to listings of the old product (`listing_refs` below the floor). No server ever ran on `legacy`.
- Medians and widening options of HOMI's own.

## Done when

- With all listing features, `source.reference` and `source.cities` on `native`, no legacy configuration and HTTP
  forbidden: feed (every sort, whole walk), count, new, flow, map, card and preview answer from the owner listings with
  `meta.source` `native`; the contact of an owner listing works as on the mix.
- A radar poll on `native` finds a new owner listing, and the bot's card of an owner listing is built on `native`.
- The mixed feed's tests pass unchanged, and the contract and parity tests run on the third driver as the table says.
- `security:check` and `launch:check` pass their legacy lines without a key when nothing names `legacy`, and still fail
  when something does.

## The tests that list the drivers

The assertions about `stub` and `legacy` stay as they are; nothing is deleted. `native` runs on owner listings published
by the test (`Tests\Support\NativeListings`).

| Test | What `native` needs |
|---|---|
| `Contract/DriverParityTest`, statuses and shapes | the lists (feed, empty, mixed, count, new, map) with owner listings published first; page 2 with more than five |
| the same, `flow` with widen options | left out: no options (L5); `flow, default search` runs |
| the same, cards, contact and translation of legacy numbers | left out and named in a constant beside `PARITY_NATIVE_LACKS`; the unknown number still answers 404 |
| the same, filled fields | stays a comparison of `stub` and `legacy` |
| `Contract/OpenApiConformanceTest` | the same lists; card and preview of an owner listing; contact of one in `phone` mode; translation answers 404 in the shared error shape |
| `Api/V1/Listings/FeedContractTest`, unbound driver | the test takes the `native` binding away first |
| `Launch/LaunchCheckTest`, a driver that is not bound | the same |
| `Sources/SourceCommandsTest`, list of drivers | `stub, legacy, native` for the eight listing features |
| `Sources/ListingSourceWrapTest` | names `native` in its expectation |
| `Contract/SourceHonestyTest` | a page of owner listings answers `meta.source` `native` with stubs forbidden |
