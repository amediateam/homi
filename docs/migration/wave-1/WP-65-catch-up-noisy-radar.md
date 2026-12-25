# WP-65 — Catch-up: the noisy radar's narrow step

| Field | Value |
| ----- | ----- |
| Stage | B (the Mini App), with two small backend changes (the action-log catalogue and a stub scenario) |
| Status | WAITING (merged in #200; what remains is in the queue) |
| Depends on | intake `index-BUU2_cHg` (`baseline.md`, rows 65 – 69); WP-30 (radars, nudges), WP-25 (filters sheet), WP-39 (save phases and rolling numbers), WP-90 (the feed radar card's phases), WP-47 (the action log) — all merged. It goes right after the intake (DEC-129) |
| Size | about 900 changed lines with tests, M (the integrator's estimate: the noisy check and the three entry points about 150, the step and its address about 300, the footer about 80, the two events front and back about 60, the stub scenario about 40, tests about 270) |
| Behaviour reference | `03` §2 (SCR-030, SCR-040, SCR-046, SCR-047), §3.1, §3.3, §3.4, §3.6, §4 (BR-APP-129 … BR-APP-131), §5b (LB-APP-092 … LB-APP-094); `02` BR-API-200, Q-API-093; `08` API-006, API-019, API-034; `05` TMA-022, TMA-023; `wave-1/baseline.md`, built code behind the pin, rows 65 – 68; `$KVADRO_ROOT/demo/app/docs/releases/2026-12-10_index-BUU2_cHg/REPORT.md` |
| Needs from the production track | the regular deploy; no migration, no route, no environment key. Nothing of it shows while radars are off (`RADAR_CREATION_ENABLED` unset, DEC-51); the checks inside Telegram run with WP-57, when radars are switched on |

## Goal

The built Mini App behaves as the pinned release `index-BUU2_cHg.js`: a radar that would send 15 or more listings a
day is not created at once. The new-radar sheet first offers the step «Уточним радар» (a budget «до N» and rooms, or
«Включить как есть»), opened by the sheet's first «Включить радар» or, from the feed's radar card, the return banner
and the follow nudge, directly on the step; the sheet's button carries «≈N в день»; the two new journal events are
sent and stored.

## Scope

In (paths under `frontend/app/` unless they start with `frontend/packages/` or `backend/`; sizes are estimates):

- Row 65, about 150 lines: `isNoisyFlow` and the noisy check of the feed's radar card, the return banner and the follow
  nudge; the new-radar address learns the entry `prompt` and the step (BR-APP-129).
- Row 66, about 300: the step in the new-radar sheet — the first-tap check, the step's header and body, «Включить как
  есть», Back and the header arrow (BR-APP-130).
- Row 67, about 80: the new-radar footer — the button over the full width with «≈N в день», the flow line hidden at
  one a day or more, the count above the button (BR-APP-131).
- Row 68, about 60: `narrow_step_shown` and `narrow_step_skipped` in `track()` and in the action log's catalogue.
- A stub scenario `flow_noisy` of `GET /listings/flow`, about 40: the stub catalogue (32 listings, `days` 7) can never
  reach 15 a day, so no test could open the step otherwise.

Out:

- Row 69, the seven new texts: closed by the intake's catalogue re-import.
- The search sheet's «Включить радар» (entry `filters`), the few-results note (`few`) and the radar editor: legacy
  changed none of them; the editor's button only wraps its label in a span (`save-two`), with no visible change.
- The bot's radar wizard (WP-54): legacy's bot is not part of the release.
- Any server-side threshold or a threshold served by the API: the threshold is the Mini App's constant (DEC-130).

## Decisions that bind this package

- DEC-51: radars stay off until WP-57. Every entry point of this package is already hidden while
  `useRadarsEnabled()` is `false` (WP-30 "Radars switched off": the radar card is not passed into the list, the return
  banner is never checked, the follow nudge makes no candidate, `/radars/new` gives way to the tab, the footer of the
  search sheet hides its radar button). So no pre-check `GET /listings/flow` is sent and no `narrow_step_*` event is
  tracked while radars are off; the `@radars-off` run asserts it.
- DEC-93 (as applied by WP-39 and WP-90): small UX and motion are ported as legacy has them.
- `25` §4.2: no contract change. `GET /listings/flow` already answers `week`, `days` and `options`; `POST /radars`
  already takes `entry: "prompt"`; `GET /reference` and `GET /cities` already carry the price presets. `POST /events`
  accepts any name and stores only the catalogue's, so adding two names to `config/analytics.php` changes no route,
  request or OpenAPI document.
- DEC-129 … DEC-134 (2026-12-10, «Принять все (Рекомендуется)»; `decisions/2026-12-10-developer-answers.md`): the
  six open points of the intake, each as recommended.
  - DEC-129: this package goes right after the intake of `index-BUU2_cHg`, before WP-55, as WP-90 was placed
    (DEC-120); WP-57 then switches radars on with the Mini App at the pin.
  - DEC-130: the threshold is a constant of the Mini App, 15 a day as legacy (`NOISY_RADAR_PER_DAY`); no contract
    change. Legacy's question to its own backend (`02` Q-API-093) stays legacy's.
  - DEC-131: Telegram's Back on a sheet opened directly on the step closes the whole sheet, as legacy (`03`
    LB-APP-092); the header arrow opens the full sheet; on a step opened by a tap Back returns to the full sheet.
  - DEC-132: `narrow_step_skipped` is sent on the tap of «Включить как есть», before the create, also when the create
    then fails or finds the radar on, as legacy (`03` LB-APP-093).
  - DEC-133: the follow nudge decides with the flow it read when it was shown (at most about 10 s old), with no new
    request; the card and the banner read the flow before the create.
  - DEC-134: the flow is checked before the check for an existing radar, as legacy (`03` LB-APP-094); «Включить как
    есть» for a search whose radar is already on then gives HOMI's «уже включён» answer (`kind: existing`).

## Design

### The noisy check (row 65)

- `features/radars/noisy.ts` (new, no directive): `NOISY_RADAR_PER_DAY = 15` and `isNoisyFlow(flow: LiveFlow | null)`
  — `true` when `flow !== null`, `flow.days > 0` and `flow.week / flow.days >= 15`. `normalizeFlow` of
  `features/filters/flow.ts` already turns a failed or malformed answer and `days: 0` into `null`, which is not noisy.
- `readFlow` of `features/nudges/useFollowNudge.ts:322` (`GET /listings/flow` through `/bff` with the filters sheet's
  query) moves to `features/filters/readFlow.ts` and gains an optional signal, so the follow nudge, the entry points
  and the sheet share one reader. A thrown error or a failed answer gives `null`.
- In HOMI's mixed feed `week` also counts the matching native listings while `days` and the options are legacy's
  (`docs/api/README.md`, WP-86); the ratio is the same estimate the flow line already shows, and nothing here corrects
  it.

### The entry points (row 65)

All three open the step through the new-radar address
`routes.radarNew(toSearchParams(filters), entry, { step: "narrow" })` →
`/radars/new?<search>&entry=<entry>&step=narrow`. `lib/navigation/routes.ts`: `RADAR_NEW_ENTRIES` gains `prompt`
(the follow nudge), so `isRadarNewEntry` passes it to `RadarCreateSheet`, and `radarNew` takes the optional step.

- **The feed's radar card** (`features/nudges/FeedRadarCard.tsx`, custom filters): the tap keeps WP-90's save phase —
  `busy` at once, a second tap ignored — and first awaits `readFlow(filters)`. Not noisy → `subscribe(filters, "feed",
  …)` as today. Noisy → the button returns to `idle` and `nav.push` opens the address above with `entry=feed`. Default
  filters are unchanged (the sheet without the step; its first tap checks).
- **The return banner** (`features/nudges/ReturnNudge.tsx`, custom filters): the banner ends as today, then
  `readFlow(filters)`; not noisy → `subscribe(filters, "return")`; noisy → the address with `entry=return`.
- **The follow nudge** (`features/nudges/FollowNudge.tsx`): «Включить» decides with its `flow` prop, read when the
  nudge was shown (DEC-133); not noisy → `subscribe(filters, "prompt")`; noisy → the address with `entry=prompt`.
- A search sent to the sheet keeps no `sort` (as `routes.radarNew` already does for the card and the banner).

### The step in the new-radar sheet (row 66)

State and address:

- The step shows exactly while the address holds `step=narrow`. A sheet opened with it (the entry points above) shows
  the step at once; the first «Включить радар» of a sheet without it opens it with `useLayerState("step").open("narrow")`
  (`step` is already a layer key, WP-26), so Telegram's Back closes the step and leaves the full sheet. A sheet opened
  with the step in its own address is closed whole by Back (DEC-131), as legacy's `askFirst`. The layer push is
  shallow, so `formKey` keeps the draft (verify, as for `pick=city`).
- The header arrow: on a step opened by a tap it is `back()`; on a step that came with the address it replaces the
  address without `step` (shallow), so the full sheet shows and Back still closes the sheet. Check the standalone
  copy: `RadarCreateSheet` already guards a directly loaded address whose layer is replaced at depth 0 (its comment
  on `pick=city`).
- `asked` (local to the form): `true` once the step was shown in this opening, or from the start when the address
  holds the step; the step is offered at most once per opening. `stepFrom`: `filtersKey` of the draft when the step
  was shown (or of the start filters); `untouched` is `filtersKey(draft) === stepFrom`, so taking a chip and taking it
  back is untouched again (legacy compares the JSON of the filters).
- `stepRate`: the live flow's rate per day, frozen once the draft is touched — updated while untouched and at one a
  day or more (legacy's `narrowRate`), so the subtitle keeps the number the user came in with.

The first tap of «Включить радар» (`radar-new`, not `asked`):

1. Set the save phase `busy`; `readFlow(draft)` without an abort; a `null` answer falls back to the live flow of
   `useLiveStats`; then `idle`.
2. Noisy → a light haptic, `asked = true`, `stepFrom = filtersKey(draft)`, open the step, scroll the sheet's body to
   the top, `track("narrow_step_shown")`; nothing is created.
3. Not noisy → the create of today (`useSubscribe().subscribe(draft, entry, relaxed, …)`), which sets `busy` again.

On the step, the button is «Включить как есть» (`sheet.narrowAsIs`) while untouched, else «Включить радар». A tap
sends `track("narrow_step_skipped")` first when the step shows and the draft is untouched (DEC-132), then
creates without a second check. A sheet opened on the step sends `narrow_step_shown` once when it mounts (one per
form key, not per render).

Header and body on the step:

- The leading control is a back arrow (`ChevronLeft`, aria `actions.back`) instead of ×; the title is
  `sheet.narrowTitle` «Уточним радар»; the right side is an empty slot instead of «Сбросить». `RouteSheet` already has
  a `leading` slot.
- The body is `NarrowStep` (`features/filters/NarrowStep.tsx`, new): the subtitle `sheet.narrowSub`
  («≈{n} объявлений в день — много. Советуем указать бюджет и комнаты, но можно и без этого», a plural on
  `n = round(stepRate)`) when `stepRate ≥ 1`; the section `sheet.narrowPrice.<deal>` («Бюджет в месяц», «Бюджет за
  сутки», «Бюджет») with the price presets as chips only; the section `sheet.narrowRooms` «Комнаты» with `RoomsPicker`
  when `sections.rooms` is on. The chips are those of `PriceSection` — the city's list of `GET /cities`, else the
  reference's (`presetSource`, `useMoney().presets`, `applyPreset`, `isPresetSelected`), «до {amount}» — extracted into
  `PricePresetChips` (`features/filters/sections/PriceSection.tsx`) without the from/to fields. A chip is on as the
  maximum without a minimum; a tap sets the maximum and clears the minimum, a tap on the chip that is on clears it.
- The footer keeps the relax chips of the flow on the step (legacy's `FlowHint` shows its options there too); a relax
  chip changes the draft, so the step counts as touched.

### The new-radar footer (row 67)

`FiltersFooter` in `radar-new` only (the edit and search modes are unchanged):

- `perDay` = `week / days` of the live flow (0 without one). At `perDay ≥ 1` the flow line is not rendered (its
  number is on the button); below one, or without a flow, it shows as today («… за неделю», «… таких не было»).
- «Сейчас подходит: {n}» stays a line above the button (HOMI already lays it out so), and is hidden on the step.
- The button spans the full width and shows two lines: its label and, at `perDay ≥ 1`, «≈{n} в день» (`alert.day`,
  `n = round(perDay)`, rolled as the other numbers, WP-39) in a 12 px, weight 500, 75 % opacity line under it
  (legacy's `.save-two` / `.save-rate`). The save phase (spinner, tick) covers both lines.
- The step's body: a column with 28 px gaps and 8 px top padding, sections without their own margin, the subtitle at
  15 px with line height 1.35 and pretty wrapping (`.narrow-step`, `.narrow-sub` of `filters.css`).

### The two events (row 68)

- `lib/analytics/events.ts`: `narrow_step_shown: Empty` and `narrow_step_skipped: Empty` in `JournalEvents` and
  `JOURNAL_EVENTS` (30 → 32); `tests/analytics/callsites.test.ts` counts them.
- `backend/config/analytics.php`: the two names with no properties in `events`, beside `follow_prompt_*`; not
  `server_only`. `tests/Feature/Analytics/ActionLoggerCatalogueTest.php` (21 → 23 client names) and the dataset of
  `tests/Feature/Api/V1/EventsContractTest.php` gain them. `docs/api/openapi.json` does not change (`POST /events`
  documents no names); run `composer openapi:check` anyway.

### The stub scenario

`StubListingSource::flow()` answers `week` 140, `days` 7 (20 a day, legacy's `narrowApi` mock) under the scenario
`flow_noisy`, with the options of today's rule; `docs/api/README.md` lists it under the listing methods' scenarios,
and the Playwright specs set it through the `homi_stub_scenario` cookie. A scenario that a method does not know is
ignored, so the radar methods of the same spec answer as usual.

## Files

- New: `features/radars/noisy.ts`, `features/filters/readFlow.ts`, `features/filters/NarrowStep.tsx`;
  `tests/radars/noisy.test.ts`, `tests/filters/NarrowStep.test.tsx`; `e2e/narrow-step.spec.ts`.
- Changed: `lib/navigation/routes.ts` (`prompt`, the step of `radarNew`), `features/nudges/{FeedRadarCard,ReturnNudge,
  FollowNudge,useFollowNudge}.ts(x)`, `features/radars/RadarCreateSheet.tsx`, `features/filters/{FiltersForm,
  FiltersFooter}.tsx`, `features/filters/sections/PriceSection.tsx`, `lib/analytics/events.ts`, the tests of those
  files and `tests/analytics/callsites.test.ts`, `e2e/feed-radar.spec.ts`, `e2e/follow-nudge.spec.ts`.
- Backend: `config/analytics.php`, `app/Services/Sources/Stub/StubListingSource.php`, the two analytics tests above, a
  test of the scenario; `docs/api/README.md` (the scenario).
- Docs: `wave-1/baseline.md` (rows 65 – 68 closed), this specification's "As built" and "Handoff", the queue row.

## Steps

1. `noisy.ts`, `readFlow.ts` (moved from `useFollowNudge.ts`), unit tests of the threshold (14.9, 15, `days` 0, `null`).
2. The routes: `prompt` and the step of `radarNew`; their tests.
3. The two events, front and back, with their tests; the stub scenario and its test.
4. `PricePresetChips` out of `PriceSection` (no behaviour change; its tests stay green), then `NarrowStep`.
5. The step in `FiltersForm` / `RadarCreateSheet`: the first-tap check, the address, the header, the events.
6. The footer of `radar-new`.
7. The three entry points.
8. End-to-end specs with radars on and the scenario `flow_noisy`; the `@radars-off` assertions; the closed rows of
   `baseline.md`.

## Behaviour to reproduce

### The noisy check and the entry points (BR-APP-129; row 65)

- Noisy is `days > 0` and `week / days ≥ 15`; a failed read or `days: 0` is not noisy (legacy `.catch(() => null)`).
- The card and the banner read the flow only for custom filters, before anything is created; the follow nudge does
  not read it again. Default filters open the full sheet as before.
- The step is reached with the same `entry` the direct create would have sent (`feed`, `return`, `prompt`), and the
  create from the step sends it, with `relaxed` when a relax chip was taken.

### The step (BR-APP-130; row 66)

- Offered once per opening; the arrow and Back (on a tapped step) return to the full sheet, and the next «Включить
  радар» creates without a second check.
- The subtitle's number is the rate at the step's entry and does not follow the narrowing; it is hidden below one a
  day (and so until the live flow of a sheet opened on the step has answered).
- «Включить как есть» while untouched (a chip taken back counts as untouched); `narrow_step_skipped` only then.
- Telegram's SettingsButton closes the sheet as it does today; legacy resets its `askFirst` there
  (`useTelegramButtons.js:32` at r50), which HOMI's address gives for free.

### The footer (BR-APP-131; row 67)

- `radar-new`: full-width button, «≈N в день» under the label at one a day or more and then no flow line; the count
  line above; on the step no count line.

### Events (row 68)

- `narrow_step_shown`: once per opening, when the step shows (on mount for a sheet opened on it, on the tap
  otherwise). `narrow_step_skipped`: the tap of «Включить как есть» with the draft untouched, before the create. No
  event for a narrowed create (legacy sends none). Neither is sent while radars are off.

## Tests

- Unit (Vitest): `isNoisyFlow`; `radarNew` with the step and `prompt`; `NarrowStep` (subtitle plural forms in ru, uz,
  en; the deal's budget title; rooms hidden where `sections.rooms` is off; the chip toggling the maximum); the footer
  (the flow line hidden at ≥ 1 a day, «≈N в день» on the button, the count above and hidden on the step); the form's
  first-tap check (noisy → the step and `narrow_step_shown`, no create; not noisy → one create; a failed read uses the
  live flow; a second tap after the arrow creates without a check); the three entry points with a fake reader
  (noisy → the address with the step and the entry; not noisy → `subscribe` with the entry); `callsites.test.ts`.
- Backend (Pest): the catalogue holds the two names; `POST /events` stores them; the scenario `flow_noisy` answers
  140 / 7 and the default answer is unchanged.
- End-to-end (Playwright, radars on, `flow_noisy`): legacy's 14 scenarios of the release (`WP-33`, "Scenarios of
  legacy release `index-BUU2_cHg.js`"); `@radars-off`: no `GET /listings/flow` from the card's path and no
  `narrow_step_*` in the journal.

## Acceptance checklist

Run in ru, uz and en, light and dark, inside Telegram on staging, once WP-57 switches radars on.

- [ ] «+» on the radar tab with a wide search: the button reads «Включить радар» over «≈N в день», no flow line; the
      first tap shows the spinner, then «Уточним радар» with «≈N объявлений в день — много…», the budget chips and the
      rooms; «Включить как есть» creates the radar as it was.
- [ ] On the step a chip turns the button into «Включить радар»; taking it back gives «Включить как есть» again; the
      created radar holds the budget.
- [ ] The header arrow and Telegram's Back on a tapped step return to the full sheet; the next «Включить радар»
      creates at once.
- [ ] The feed's radar card, the return banner and the follow nudge on a noisy custom search open the sheet on the
      step; Back closes it; «Включить как есть» sends the radar with `entry` `feed`, `return` or `prompt`.
- [ ] The same entry points on a quiet search create the radar at once, as before.
- [ ] The action log holds `narrow_step_shown` and `narrow_step_skipped` rows.
- [ ] While radars are off nothing of it shows and no pre-check request is sent.
- [ ] `composer ci:check`, `pnpm -r lint`, `pnpm -r typecheck`, `pnpm -r build`, the unit, component and end-to-end
      suites are green; `composer openapi:check` and `pnpm types:check` pass.
- [ ] Rows 65 – 68 of `baseline.md` (built code behind the pin) are marked closed.

## As built

The package is built as designed, in the eight steps above. Points decided in the code (rule 6):

- **The step's state is a hook.** `features/filters/useNarrowStep.ts` (not in the file list) holds `asked`, `from`
  (`filtersKey` when the step showed), the frozen rate, the waiting check and the two events, so `FiltersForm` only
  wires it (`enabled` in `radar-new` alone; the editor and the search sheet never check). The check is a ticket: an
  answer that arrives after the copy was hidden does nothing; one that arrives after the address changed (the user
  left, or opened the city picker inside the sheet) puts the button back to rest and does nothing else — no step and
  no create (legacy would still create; review). The button shows the `busy` phase and ignores a tap while the check
  runs.
- **The answer acts on the latest draft** (the lead's decision of 2026-12-10, a deliberate deviation from legacy's
  stale closure): a chip tapped while the button is busy counts — a quiet answer creates with it, a noisy one opens a
  step that is untouched for that draft (`useNarrowStep` keeps the latest render's draft, flow and create in a ref).
- **The tap checks the switch too** (DEC-51): while radars are not known to be on (no reference data, or off) a tap
  creates as before WP-65 — no read, no step, no event — and meets the API's `403`.
- **Back at depth 0** (the lead's decision of 2026-12-10, DEC-131): on a reload of `/radars/new?…&step=narrow`,
  `parentOf` gives `/radars`, since at depth 0 the step can only have come with the address.
- **The mount event waits for the switch.** A sheet loaded directly with `step=narrow` renders before the reference
  data is there (the server HTML), so `narrow_step_shown` of a sheet opened on the step is sent once
  `useRadarsEnabled()` is `true`, never while radars are off (found by the `@radars-off` run).
- **The arrow on a step that came with the address** is `drop()`, new in `lib/navigation/useLayerState.ts`: the
  parameter is removed by a shallow `history.replaceState` and the counted stack's top is replaced, so the full sheet
  shows and Back still closes the whole sheet (DEC-131). On a tapped step the arrow is `close()` (back).
- **The header.** `BottomSheet` of `@homi/ui` showed `leading` beside ×, not in its place; the full variant now puts
  `leading` in the left cell instead of × (`packages/ui/src/components/BottomSheet.tsx`, outside the file list; no
  other caller passes `leading` to the full variant). On the step the right side is empty.
- **The chips.** `PricePresetChips` has two layouts: `strip` (the price section's horizontal scroll, unchanged) and
  `wrap` (the step, a wrapping `ChipRow`, legacy's `.narrow-step` chips); `ChipRow` now takes `div` props.
- **The body's styles** are Tailwind classes on `NarrowStep` (28 px gaps, 8 px top, 15 px / 1.35 pretty subtitle),
  not a `filters.css` rule.
- **`readFlow` swallows everything**, an abort included, and gives `null`; the sheet then decides with the live flow
  of `useLiveStats`, the entry points create as before.
- **The card and the banner finish after an unmount.** A check started by the feed's card or the return banner goes
  on when the feed re-renders without them and then subscribes, as legacy's `enableRadar`; a noisy answer opens the
  sheet only while the address is still the one of the tap, never over a screen reached meanwhile.
- **The follow nudge** decides with the flow it was shown with (DEC-133); its quiet path is unchanged (row 12 of
  WP-33's table stays covered by `e2e/follow-nudge.spec.ts`).
- **The stub.** `StubListingSource::NOISY_WEEK = 140`; under `flow_noisy` the flow answers 140 / 7 with the options of
  today's rule; `GET /listings/count` and the other methods ignore the scenario.
- **End-to-end.** `e2e/narrow-step.spec.ts` covers WP-33's rows 1 – 11, 13 and 14, and the arrow then Back on a step opened by the card, in both session projects (row 12 is
  the existing follow-nudge test). The cases on a default search answer `/bff/radars` with an empty list (the fixture
  radars cover every Tashkent default search); row 9 loads `/radars/new?deal=sale…` directly, because the stub's sale
  feed is too short for the card. The older specs that asserted the button's exact text now match `^Включить радар`,
  as «≈N в день» sits in the same button. `e2e/radars-soon.spec.ts` (`@radars-off`) checks that no `narrow_step_*`
  event is sent in any of its tests, that the feed sends no `GET /listings/flow` from the card's path, and that a
  direct load of the new-radar sheet with `step=narrow` ends on «скоро».
- **Mutations** (each reverted): the threshold `>=` → `>` and 15 → 16 (caught by `noisy.test.ts` and
  `FollowNudge.test.tsx`); no `asked` check (six `RadarForms` step tests); `narrow_step_skipped` after the create (two
  tests) and without the untouched condition (the chip test); the card ignoring the radars switch (two
  `FeedRadarCard` tests, WP-30's gate); the mount event without `radarsOn` (the `RadarForms` radars-off step test).
  Fix round: the address check before the button's reset, the tap path without `radarsOn` (two tests), `drop()`
  without `replaceTop` (two `history` tests), `parentOf` without the step rule, `from` and the create from the tap's
  draft (one test each), no ticket check, no scroll to the top, and the card's and the banner's push without the
  address check (one test each).
- **Run locally** (`scripts/dev/e2e-local.sh`, both session projects): `narrow-step`, `feed-radar`, `follow-nudge`,
  `radar-forms`, `return-nudge`, `radar-subscribe`, `journeys/search-to-radar`, and `radars-soon` with
  `E2E_RADARS_OFF=1` — green. The rest of the suite runs in CI. `journal.spec.ts` «Позвонить» and
  `listing-contact.spec.ts` fail locally only: a worktree has no `backend/.env`, so the stub's `call_url` is on
  `APP_URL` `http://localhost`, not the `https://api.homi.loc` of `.env.example` that CI copies.

## Handoff

1. **The production track, with the deploy that carries this package:** nothing to set — no migration, no route, no
   environment key. While radars are off (DEC-51) nothing of it shows.
2. **WP-57** runs the acceptance checklist inside Telegram once radars are switched on, and ticks WP-33's 14
   scenarios of `index-BUU2_cHg.js`.
3. **The reviewer:** the answer that arrives after the sheet was left creates nothing (legacy creates), and one that
   arrives after a chip changed acts on the new draft (legacy's closure keeps the old one); the `BottomSheet` change
   of `@homi/ui` outside the file list.
