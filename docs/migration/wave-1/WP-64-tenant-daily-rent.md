# WP-64 — The tenant filter for daily rent (DEC-128)

| Field | Value |
| ----- | ----- |
| Stage | D (a shared filter rule asked by the bot's radar wizard; the API, the Mini App and the bot follow it) |
| Status | WAITING (#183 merged; production track: deploy, and the staging check of Handoff 1) |
| Depends on | WP-12 (the normaliser), WP-25 (the filter sheets), WP-54 part A (the wizard's tenant step and its test that pins the dropped value). The queue's place: after WP-54 part A; it may run beside WP-54 part B |
| Size | about 350 changed lines with tests, S (the integrator's estimate: backend rule, descriptions and tests about 120, `@homi/search` and the filter sheet tests about 150, the contract regeneration and docs the rest) |
| Behaviour reference | `24` §8.1 DEC-128 (`decisions/2026-12-06-developer-answers.md`); `02` BR-API-029, LB-API-025; `03` BR-APP-003, BR-APP-019, LB-APP-029; `04` BOT-045, BR-BOT-037, LB-BOT-030, Q-BOT-027; `07` C-01; `09` DEV-017, F-BOT-006 |
| Needs from the production track | Nothing to configure. With the legacy driver, whether legacy's server filters daily rent by `tenant` is unknown (Q-BOT-027): one check on staging (Handoff 1) |

## Goal

The `tenant` filter (who the place is let to: `family`, `men`, `women`) applies to daily rent as it does to long
rent, in one shared rule: the API keeps it, the Mini App's filter sheet keeps it across the switch to daily rent, and
the bot's radar wizard stores the answer it already asks for. Today the value is stripped by the normaliser for every
deal but long rent, so the bot asks a question whose answer changes nothing (DEC-128).

## Scope

In scope:

- `SearchFiltersNormaliser` keeps `tenant` for both rents; `pets` and `pets_only` stay long rent only.
- The descriptions of the `Tenant` enum and of the filter in `docs/api/README.md`, the regenerated
  `docs/api/openapi.json` and `@homi/types`.
- `@homi/search`: `switchRentTerm()` keeps `tenant` on the switch to daily rent (it still clears `pets` and
  `pets_only`, and still resets the price and `below_median`); the comments of `availability.ts`, `types.ts` and
  `transitions.ts` follow.
- The tests that pin the old rule, in the backend, the bot, `@homi/search`, the filter sheet and Playwright.
- The docs: the rule rows and the specs that state the old rule (Files).

Out of scope:

- The `DEV` flags: `dev017TenantPetsDailyRule` (hide the tenant section for daily rent) stays, off, as DEC-58 keeps
  every DEV-017 flag; DEC-128 decides the default branch, not the flag. `config('bot.dev017')` stays reserved.
- Native listings: the owner cabinet stores no deal for daily rent (`OwnerListing` has long-rent fields only), so the
  native filter and `DemandMatcher` keep their long-rent condition.
- The stub driver: it ignores `tenant` for every deal and keeps doing so.
- The legacy driver: `FiltersTranslator` already sends `tenant` for any deal; nothing changes there.
- The pets rule, the strict-combinations switch (DEV-004) and the radar matcher.

## Decisions that bind this package

- **DEC-128** (2026-12-06, «Фильтр и для посуточной»): `tenant` applies to daily rent too, in the shared filter model,
  in the bot and in the Mini App.
- **DEC-58:** the DEV-017 flags and both tested branches stay.
- **DEC-41:** one `/api/v1` contract; the change is a description only, no new parameter.
- **C-01** of `07` proposed "tenant for both rents, pets long rent only"; DEC-128 adopts its tenant half.

## Design

- **Backend.** `SearchFiltersNormaliser::normalise()` line `'tenant' => $this->onlyFor($longRent, …)` becomes a
  condition on both rents (`$deal === Deal::RentLong || $deal === Deal::RentDaily`); a sale still strips it, and with
  `filters.strict_combinations` on a sale with `tenant` is still rejected. The class docblock and the `Tenant` enum
  docblock say "long and daily rent (DEC-128)". `composer openapi:export`, then `pnpm types:generate`.
- **`@homi/search`.** `switchRentTerm(filters, 'rent_daily')` keeps `filters.tenant`. `availability.ts` is unchanged
  in logic: with the default flags the tenant section is already offered for daily rent. The comment of
  `dev017TenantPetsDailyRule` says the flag hides a filter that DEC-128 makes effective.
- **The bot.** WP-54 part A's `TenantStep` already shows the step on daily rent and keeps the answer in the draft; its
  `todo` "keeps tenant in the normalised filters of daily rent (DEC-128, WP-64)" becomes a real test, and the
  "asked and dropped" docblock goes.

## Files

- `backend/app/Services/Search/SearchFiltersNormaliser.php`, `backend/app/Enums/Tenant.php`,
  `backend/app/Telegram/Conversations/RadarWizard/TenantStep.php` (docblock only)
- `backend/tests/Feature/Search/SearchFiltersNormaliserTest.php`, `backend/tests/Feature/Bot/Wizard/OwnerTenantPetsTest.php`
- `docs/api/openapi.json` (generated), `docs/api/README.md`, `frontend/packages/types/src/generated/api.ts` (generated)
- `frontend/packages/search/src/{transitions,availability,types}.ts`, `frontend/packages/search/tests/transitions.test.ts`
- `frontend/app/features/filters/sections/RentTermSection.tsx` (comment), `frontend/app/tests/filters/{PreferenceSections,DealSections,FiltersForm}.test.tsx`,
  `frontend/app/e2e/filters.spec.ts`
- `docs/migration/02-legacy-backend-audit.md` (BR-API-029: a HOMI note), `07-business-rules.md` (C-01),
  `09-feature-parity-matrix.md` (DEV-017's tenant half), `wave-1/WP-12-contract-listings.md`,
  `wave-1/WP-25-filters.md`, `wave-1/WP-54-bot-radar-wizard.md` (its line on "today both rents" becomes true) — notes
  "amended by DEC-128", not rewrites

## Steps

1. Tests first: the normaliser keeps `tenant` on daily rent and strips it on sale (both strict modes); the wizard's
   daily branch ends with `tenant` in the normalised filters; `switchRentTerm` keeps `tenant` and clears the pets keys;
   the filter sheet keeps a chosen tenant after the switch to daily rent (unit and Playwright). Run them red.
2. The backend rule and the docblocks; `composer openapi:export`; `pnpm types:generate`.
3. `@homi/search` and the comments of the filter sheet.
4. The docs notes. `make ci-backend`, `make ci-frontend`, the e2e suite; PR.

## Tests

| Test | Proves |
| ---- | ------ |
| `SearchFiltersNormaliserTest`: `tenant` on daily rent kept, on sale stripped (and rejected with strict combinations) | the shared rule |
| `OwnerTenantPetsTest`: the daily branch's radar filters carry `tenant` | the bot stores the answer |
| `transitions.test.ts`: the switch to daily keeps `tenant`, clears `pets` and `pets_only`, resets the price | the Mini App's switch |
| `PreferenceSections.test.tsx`, `FiltersForm.test.tsx`: the chosen tenant stays after the term switch | the sheet |
| `filters.spec.ts`: a tenant chosen on long rent stays pressed after the switch to daily rent, and the apply lands `deal=rent_daily&tenant=family` in the address | end to end |

## Acceptance checklist

- [x] The normaliser keeps `tenant` on daily rent and strips it on sale (`SearchFiltersNormaliserTest`), and the legacy
      translator forwards whatever the normaliser keeps (`FiltersTranslatorTest`); no separate route test was added.
- [ ] In the Mini App, a tenant chosen on long rent stays after the switch to daily rent; the pets choice is cleared.
- [ ] In the bot, a radar made for daily rent with «Семья» shows the tenant in its summary (after WP-54 part B).
- [ ] `docs/api/openapi.json` and `@homi/types` are regenerated; `make ci-backend` and `make ci-frontend` are green.
- [ ] The docs notes of Files are written; the queue row is updated.

## As built

- `SearchFiltersNormaliser` keeps `tenant` for `rent_long` and `rent_daily`; a sale strips it and, with strict
  combinations, rejects it. Only the `Tenant` description changed in `openapi.json` and `@homi/types`.
- `switchRentTerm()` keeps `tenant` on the switch to daily rent and still clears `pets` and `pets_only`; the DEV-017
  flags and their branches are unchanged.
- The wizard's daily branch now ends with `tenant` in the radar filters (the `todo` of WP-54 part A is a test).
- Tests made red first: four in the backend, four in the frontend. Two Playwright cases: the sections case picks
  «Семья», switches to «Посуточно» and expects the chip still pressed; a second case applies and expects
  `deal=rent_daily&tenant=family` in the address (the request to `/listings` is covered by the unit tests only).
- The review's notes: the wizard's docblocks lost their "until WP-64" wording, and the comment on
  `dev017TenantPetsDailyRule` warns that turning it on would leave a tenant in the search the sheet cannot show.

## Handoff

1. **Legacy driver (Q-BOT-027).** Legacy's server may ignore `tenant` on daily rent: with the legacy source, a daily
   search with a tenant then returns unfiltered results. Check on staging with a test account; if it ignores it,
   record it under Q-BOT-027 — HOMI's rule stays.
