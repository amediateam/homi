# WP-62 — Mini App launch with a search filter

| Field | Value |
| ----- | ----- |
| Stage | E |
| Status | IN PROGRESS (branch `feat/wp-62-launch-filter`; decisions P1–P19 of 2026-12-15) |
| Depends on | WP-25, WP-36 |
| Size | about 1 100 changed lines, S–M — the grammar with its tests in `@homi/search` (about 350), the launch target, the pending rule, the mark, the redirect and the city gate with their tests (about 600), one end-to-end spec |
| Behaviour reference | `03b` LND-065, BR-LND-026, URL-064 (the showcase search that legacy sends to its SEO pages); `05` TMA-010 … TMA-012 (launch parameters); `09` DEV-067; WP-21 (`lib/deeplinks`), WP-22 (the search state in the address), WP-23 and WP-36 (the gates and the launch redirect) |
| Needs from the production track | the regular deploy of the Mini App and the backend (P14: the analytics allow-list); no migration, no environment key |

## Goal

A link `https://t.me/<bot>?startapp=f_…` opens HOMI's Mini App on the feed with the search the link names: deal,
city, district, rooms, a price ceiling and «только хозяева». The landing's showcase (WP-61, DEC-95) builds these
links for its search form and its district links, where legacy links its SEO pages; one grammar, shared by both
apps, encodes and decodes them.

## Scope

In:

- The launch filter grammar in `@homi/search`: an encoder from a partial search to the `f_…` parameter and a decoder
  back, both pure.
- The Mini App: `parseLaunch` reads a filter launch; `launchTarget` opens the feed with that search once per launch;
  the launch redirect, the pending rule and the city gate learn a target that is an address with a query.
- Tests at every layer and the checklist inside Telegram.

Out:

- The landing's links and its showcase — WP-61, which calls the encoder.
- The bot: `?startapp=` opens the Mini App directly; no `/start` payload changes (WP-52).
- Any other filter of the 25 keys: the grammar carries only what the showcase asks for. A wider grammar is a new
  decision.

## Decisions that bind this package

| # | Decision | Consequence here |
| - | -------- | ---------------- |
| 1 | DEC-95, DEV-067 | The showcase's search and district links open the Mini App's feed with the filter, not the SEO pages (Wave 3); a card opens the listing (`l_<number>-web`), which needs nothing new |
| 2 | WP-21 launch rules (TMA-010 … TMA-012) | A launch target is consumed once per launch; a reload in the same launch does not apply it again; the legacy `l_…` forms keep their meaning |
| 3 | WP-22, `25` §3.4 | The search lives in the address: the launch is a navigation to `routes.feed(toSearchParams(filters))`, never a write to a store |
| 4 | DEC-49 | No new package |

## Decided by the lead (2026-12-15)

On 2026-12-15 a Codex read-only check compared this specification with the code it builds on: WP-21, WP-22, WP-23,
WP-25, WP-32, WP-36 and WP-60. The lead spot-checked its four main claims: the `app_launch` allow-list in
`backend/config/analytics.php`, the launch mark written on a pathname match in `lib/deeplinks/launch.ts`, no `close()`
at the root in `lib/navigation/useBack.ts`, and the reference store filled by a layout effect in
`lib/reference/ReferenceProvider.tsx`. The decisions below come from that check. They bind the build and override the
sections after them where the two differ.

**Grammar**

- **P1. The filter model mapping.** The launch maps onto the real model of `@homi/search`:
  - `rent` → `deal: "rent_long"`, `sale` → `deal: "sale"`;
  - the one district → `districts: [code]`;
  - rooms through `pickRooms(filters, n)`, which on fresh defaults sets both bounds for 1 … 3 and leaves the maximum
    `null` for 4;
  - `price_max` in whole USD, as the model, the address and the API query already are. The feed's chip formats it
    through `useMoney`, so nothing new is needed for a user who shows UZS;
  - `owner: "owners"`;
  - the sort is the default `new`.
- **P2. The decoder's order of checks.**
  - The whole parameter is checked first: at most 64 characters of `[A-Za-z0-9_-]`. A longer parameter, another
    character, a missing `f_` prefix, a bad deal or a missing or malformed city gives `null`. Such a launch falls
    through to the existing rules: a plain launch, or a query deep link if the address has one.
  - The optional segments are read in the grammar's order. The first segment that is malformed, repeated or out of
    order ends the decoding; what was read before it is kept.
  - `source` is `web` only when the `-web` segment was reached.
- **P3. The encoder enforces the 64-character total.** Fields that are each valid can add up to 90 characters, so
  the encoder throws on the total as well as on each field. WP-61 builds its district links from runtime data (the
  landing's counts), so WP-61 must check a code against the grammar before it calls the encoder, and a throw must
  never reach a visitor. This is noted for WP-61; WP-62 only exports the encoder.
- **P4. District codes.** `filtersFromLaunch` keeps a district only when the reference city has it. WP-61 publishes
  the reference's canonical codes. The legacy landing data also carries `chilanzar` (the reference has `chilonzor`) and
  test codes such as `fixture_unknown`; mapping legacy aliases is WP-61's decision, not this package's. A link with an
  unknown district opens the city's feed.

**Launch target and mark**

- **P5. The target waits for the reference data.** The city and its districts come from `lib/reference`. The store is
  empty until the provider's layout effect, and it says `settled` (success or failure) and `loaded` (success).
  - While the reference is not settled, a syntactically valid filter launch is pending: no redirect yet, and the
    city gate waits (P8).
  - On `loaded` with a city the reference knows, the target is
    `routes.feed(toSearchParams(filtersFromLaunch(…), "new"))`.
  - On a failed reference or an unknown city there is no target: the launch continues as a plain launch, with the
    ordinary gates.
  - The wait is bounded: the existing `LAUNCH_PENDING_MS` counts from the first moment the launch is seen as
    pending, not only from the redirect, so a reference that never settles cannot hold the city gate.
- **P6. Precedence.** A valid `f_…` `start_param` wins over the query deep links `?listing=`, `?radar=`,
  `?owner=new` and `?news=`. For such a launch `listingNumber` and `radarId` are `null`, there is no owner form, and
  the news parameter does not open news. The `l_…` and `c_…` forms, owner, radar and news launches are unchanged; their
  tests stay as they are.
- **P7. The mark.** The existing marks stay as they are: a listing's mark keeps its number and an owner launch keeps
  its address. A filter launch's key is the parameter itself (it starts with `f_`, so it cannot collide with a number
  or an owner address), digested with the launch hash as today. The mark is written when the target has landed (P9).
  A second `launchTarget` in the same launch then gives `null`, and a new launch hash gives the address again.
- **P8. The city gate (`launchCity`).**
  - `GateInput` gains `launchCity`. Row 6 (the first-launch city picker) does not show while it is true.
  - It is true while a filter launch is pending (P5), and for the rest of the launch once its target has been
    shown. The second part is derived from the filter mark for this launch hash in `sessionStorage`, so a reload in
    the same launch keeps the picker away.
  - A plain launch has no filter, so `launchCity` is false whatever the storage holds.
  - The gate's effect must depend on the reference's settled state and on the pending state, not only on the city
    count, so the picker cannot flash for one frame before the bypass is known.
  - `city_chosen` stays false and the launch's city is not saved: no settings write carries a city during the launch.
- **P9. When the target has landed.** The pending wait ends only when all three hold:
  - the address is the feed's path;
  - the address has an explicit `city` parameter;
  - `toSearchParams(fromSearchParams(address))` equals the target's search.

  The path alone is not enough: the bare `/` already parses to the default Tashkent rent search, so a city-only
  launch would be marked before the redirect lands.
- **P10. The redirect.** A filter target is opened with one `replace`, so the feed stays the first page of the
  history: Back on it is Telegram's own Close. A listing target is pushed as today.

**Behaviour while the gate is off**

- **P11. A launch with no saved city.** With the gate off, the Mini App runs a whole launch with `me.city === null`.
  The build traces, under the stub scenarios `no_city` and `first_launch`:
  - the first paint of `/` before the replace;
  - the map tab;
  - a re-tap of the feed tab;
  - the radar sheet.

  Each must take its city from the address or the default city, and never show the city picker or fail. The trace
  and its fixes go into the Handoff.
- **P12. The language picker comes first.** On a first launch (`first_launch`: no language and no city chosen) the
  language picker still shows. The filter target survives the pick and lands after it, as a listing target does.

**Analytics**

- **P13. `app_launch` carries the launch's intent.**
  - `entry` gains the value `filter`, and an optional `source` with the one value `web` is added. Both are set at
    parse time, from the decoded filter. The event is sent before sign-in, so it records the link's intent, not a
    landed search.
  - The frontend type in `lib/analytics/events.ts` and the backend allow-list in `backend/config/analytics.php`
    change together, for `app_launch` and for `app_opened`, whose `entry` takes the same values.
  - The 21 legacy events keep their payloads. `POST /events` does not enumerate these properties in
    `docs/api/openapi.json`, so the contract does not change.
  - `Launch.source` is the filter's `source`. It already drives the no-access screen's bot link and report.
- **P14. The production-track row changes.** P13 touches the backend's analytics configuration, so the package is no
  longer frontend-only: it is deployed with the regular backend deploy. There is still no migration, no environment
  key and no source switch.

**Tests (amends rows 2 and 3)**

- **P15. Back.** Row 3's "Back closes the Mini App (the fake's `close` is called)" is replaced. Playwright asserts
  that the Telegram BackButton is hidden on the filtered feed and that the history has no unfiltered entry under it
  (depth 0). Telegram's own Close is checked by hand inside Telegram (the acceptance checklist).
- **P16. Reload.** The reload case changes a filter after the launch has landed, reloads, and asserts that the edited
  search survives. A reload of an unchanged address cannot tell a second replace from none.
- **P17. A different launch hash.** The synthetic `initData` of `@homi/testing` has a fixed hash. The "next plain
  launch" and "open the link again" cases need another one. `initData` and `launchApp` gain a `hash` option; the
  default stays the 64 zeros.
- **P18. What the feed shows.** The end-to-end spec asserts:
  - the rooms, price and owner chips in the header;
  - the district in the address, the filter count and the full sheet's selected district (the header has no district
    chip);
  - that no settings write carries a city during the launch.
- **P19. Test paths.** The app's tests live under `frontend/app/tests/`: `tests/deeplinks/{parse,launch}.test.*` and
  `tests/gates/{resolveGate,GateRedirector}.test.*`. The grammar's tests are `frontend/packages/search/tests/launch.test.ts`
  as the specification says. The end-to-end spec copies `launchApp(page, { startParam })` from `e2e/launch.spec.ts`
  and uses `setScenario(page, "no_city" | "first_launch")`.

## Design

### Grammar

`packages/search/src/launch.ts`, exported from `@homi/search`:

```text
f_<deal>-c<city>[-d<district>][-r<rooms>][-m<price>][-o][-<source>]

deal      rent | sale                 rent → deal rent_long, sale → deal sale
city      [a-z][a-z0-9_]{1,30}        a city code of the reference data
district  [a-z][a-z0-9_]{1,30}        a district code of that city
rooms     [1-4]                       pickRooms(n): 4 means «4 and more», as the filter's room chips
price     [1-9][0-9]{0,6}             price_max in whole USD
o         —                           owner = owners («только хозяева»)
source    web                         where the link was made (the landing); analytics only
```

- Segments come in this order, each at most once; the whole parameter is at most 64 characters of
  `[A-Za-z0-9_-]`: the bound `lib/deeplinks/build.ts` applies to bot `start` payloads; the repository documents no
  `startapp` limit, so the same bound is kept for safety (the longest showcase form has 48).
- `encodeLaunchFilter(input: { deal: "rent" | "sale"; city: string; district?: string; rooms?: number; priceMax?:
  number; ownersOnly?: boolean; source?: "web" }): string` throws on a value outside the grammar (the landing builds
  its links at render time, so a bad value fails the build or the test, never a visitor).
- `decodeLaunchFilter(param: string): LaunchFilter | null` never throws. `null` when the prefix, the deal or the city
  is missing or malformed. A later segment that is malformed, repeated or out of order ends the decoding: what was
  read before it is kept, the rest is dropped (*integrator's choice: a partly valid link still opens the deal and
  city it names*). The grammar's own bounds (rooms 1 … 4, a price of at most seven digits) are the only range checks;
  `FILTER_LIMITS` allows any safe integer, so it drops nothing here.
- `filtersFromLaunch(filter: LaunchFilter, city: { code: string; districts: readonly { code: string }[] } | null):
  SearchFilters | null` starts from `defaultFilters(deal, city)`, applies the district, `pickRooms`, `price_max` and
  `owner`, and passes the result through `normalizeFilters`. `normalizeFilters` checks codes only by their form, so
  the city of the reference data is passed in: an unknown city gives `null` (no target), a district the city does not
  have is dropped (*integrator's choice*).

### Mini App

- `lib/deeplinks/parse.ts`: `Launch` gains `filter: LaunchFilter | null`, read from `start_param` when it starts with
  `f_`; `source` is `web` for `-web` and `null` otherwise. `listingNumber` stays `null` for such a launch, so every
  existing rule for `l_…` is unchanged.
- `lib/deeplinks/launch.ts` (today written for a listing target: a target is compared by its path only, and the mark
  `homi-launch-done` takes a listing number):
  - `launchTarget` returns, for a filter launch, `routes.feed(toSearchParams(filters, sort))` with the filters of
    `filtersFromLaunch` (the city from the cached reference data, `lib/reference`), unless this launch has already
    shown it.
  - The mark generalises from a number to a key: `l:<number>` for a listing, `f:<parameter>` for a filter, digested
    with the launch hash as today (`launchMark`, `listingOpened`), and written when the target has been shown, for
    both kinds (`targetNumber` becomes `targetKey`).
  - `launchPending` compares a filter target by the whole address: the path and the search parameters as
    `fromSearchParams` reads them, not the path alone — the feed's path `/` is also the address the Mini App opens on,
    so a path match would end the wait before the redirect lands and `LAUNCH_PENDING_MS` would never apply.
- `features/shell/LaunchRedirector.tsx`: a filter target is opened with `replace`, not `push`, so Back from the
  filtered feed closes the Mini App as from any first page instead of showing the unfiltered feed under it
  (*integrator's choice*); a listing target is pushed as today.
- `features/gates/resolveGate.ts` and `GateRedirector.tsx`: the city picker waits today only while the address is a
  listing or `launchPending()` is true, so a listing launch delays the picker, it does not skip it. A filter launch
  skips it for the whole launch: a new input `launchCity` (true from `consumeLaunch()` of a filter launch until the
  Mini App closes) is read next to `launchPending` in the city row. `city_chosen` stays false, so the next plain
  launch asks for the city; the launch's city is not saved (*integrator's choice: the link names its city, and a
  picker over the filtered feed would hide what the visitor asked for*).
- Analytics: the launch event of WP-32, when it exists, carries `source` (`web`) and `entry: "filter"`.

## Files

All paths under `frontend/`.

- `packages/search/src/launch.ts`, `packages/search/src/index.ts`, `packages/search/tests/launch.test.ts`
- `app/lib/deeplinks/parse.ts`, `app/lib/deeplinks/launch.ts`, their tests under `app/lib/deeplinks/`
- `app/features/shell/LaunchRedirector.tsx`, `app/features/gates/resolveGate.ts`,
  `app/features/gates/GateRedirector.tsx` and their tests
- `app/e2e/launch-filter.spec.ts`

## Steps

1. Read WP-21's `lib/deeplinks`, WP-22's `lib/search`, `resolveGate` and the launch redirect of WP-23 and WP-36, and
   `05` TMA-010 … TMA-012.
2. The grammar: encoder, decoder, `filtersFromLaunch`, with the unit tests of row 1.
3. `parseLaunch`, `launchTarget`, the generalised mark and the whole-address pending rule; the replace in
   `LaunchRedirector`; the `launchCity` row of `resolveGate`; unit tests of row 2.
4. The end-to-end spec; `make ci-frontend`; PR; deploy with the production track; the checklist inside Telegram.

## Behaviour to reproduce

Legacy has no such launch: its showcase sends the same search to an SEO area page
(`<section>/tashkent/[<district>/]?rooms=<1–4>&max=<USD>&owners=1`, BR-LND-026). HOMI keeps the meaning of each
field: the deal of «Снять / Купить», Tashkent, the district chosen in the form or the district link, the rooms
1 … 4 (4 = 4+), the budget as a ceiling in USD, «только хозяева». An empty form opens the feed of the deal in
Tashkent.

## Tests

| # | Layer | Test | Cases |
| - | ----- | ---- | ----- |
| 1 | Unit (`@homi/search`) | `launch.test.ts` | encode → decode round trip for every field; `f_rent-ctashkent` alone; `f_sale-ctashkent-dmirzo_ulugbek-r4-m250000-o-web` (the longest showcase form, 48 characters); a bad deal, a missing city, a 65-character parameter, an unknown segment, a repeated segment and segments out of order; the encoder throws on rooms 5, on a price of 0 and on an eight-digit price; `filtersFromLaunch` drops a district the given city does not have and gives `null` without a city; rooms 4 → `rooms_min` 4 without a maximum |
| 2 | Unit (app) | `parse`, `launch`, `resolveGate`, `LaunchRedirector` tests | `start_param` `f_…` → `filter` set, `listingNumber` null; `l_…` launches unchanged; `launchTarget` gives the feed address with the expected search; `launchPending` stays true on `/` without the search and ends on the filtered address; the mark is written for a filter target, so a second call in the same launch gives `null` and a new launch hash gives the address again; the filter target is replaced, a listing pushed; the city row is skipped for a filter launch and not for a listing launch |
| 3 | End to end (Playwright, stub driver) | `launch-filter.spec.ts` | the fake Telegram launches with `f_rent-ctashkent-dyunusobod-r2-m700-o-web` → the feed address carries that search and the chips show it; reload → the same page, no second redirect; Back closes the Mini App (the fake's `close` is called); a first launch without a saved city shows the filtered feed without the city picker, and the next plain launch shows the picker |

## Acceptance checklist

- [ ] A showcase link from the landing on staging opens HOMI's Mini App on the feed with the district, rooms, budget
      and «только хозяева» of the form, in rent and in sale.
- [ ] A reload inside the same launch stays on the page; opening the link again applies it again; Back from the
      filtered feed closes the Mini App.
- [ ] A first-time user reaches the filtered feed without the city picker; the next plain launch asks for the city.
- [ ] A listing link `l_<number>-web` behaves as before.
- [ ] A broken parameter opens the Mini App as a plain launch, without an error.
- [ ] Unit, end-to-end and `make ci-frontend` are green.

## Handoff

Empty — nobody has started this package.
