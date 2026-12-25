# WP-96 — HOMI's own reference data

Depends on: nothing. Decisions: DEC-154, DEC-155.

## Goal

`GET /reference` and `GET /cities` answered by a `native` driver from HOMI's database. The contract does not change.

## Work

1. Tables for cities (code, names in ru, uz and en, centre, zoom, `is_region`, `has_metro`, order), districts and
   zones, with a model, a factory and a seeder. The seeder reads a committed data file and can run again.
2. The first data: the entries of `backend/resources/fixtures/v1/reference` as they are.
3. `NativeReferenceSource` implements `ReferenceSource` (`config/sources.php`, capability `reference`). The repository
   default stays `stub`.
4. The rate: a stored value with its date and a daily scheduled command that reads the Central Bank's JSON (`Ccy`
   `USD`, `Rate` per `Nominal`). A failed or implausible answer keeps the last value; a request never calls the bank.
5. Renovations, appliances, features and price presets come from the same committed data.
6. `cities()`: the counts are zeros, there is no typical price and `has_median` is `false` until the `native`
   listings exist.

## Checked while building

- A city with no listings: the Mini App's city list shows its counts as zeros (`CityList`), and the radar wizard of the
  bot names no typical price. Neither hides the city.
- Before the first successful fetch the rate is the one of the data file, written by `reference:load`. With no city
  both methods answer `503 source_unavailable`; with no stored rate only `GET /reference` does.

## As built

- Data: `backend/resources/reference/reference.json`; tables `reference_cities`, `reference_areas`, `exchange_rates`.
  Renovations, appliances, features, languages and the price presets are read from the file.
- `reference:load` (the deploy and the development seeder run it) and `reference:refresh-rate` (09:05, 10:05 and 11:05,
  Asia/Tashkent; `--force` accepts an older day or a change over 20 %). A bank answer of a day more than 7 days
  ahead is always refused (a stored day that far ahead, from a slip in the data file, holds nothing back), and so is an
  answer over 1 MB. A changed rate runs `owner:reprice`. When the bank switches its answer to the next
  day's rate was not checked, so the reads stay in the morning.
- The built answer of `GET /reference` is cached per language under a version that a load and a new rate renew.
- `typical_price` and `price_presets` without a deal are now `{}` for every driver; they were written as `[]`.
- The server's copy of `homi-deploy` had to be installed again to run `reference:load`: done on 2026-12-25
  (`docs/ai/reports/production-notes.md` §19).
- Nothing watches for a rate that stopped updating, beyond the warning in the log.

## Done

- The cross-driver contract tests (`backend/tests/Feature/Contract`) pass with `native`.
- Tests of the rate command: success, failure, implausible value.
- An independent review of the diff (rule 8).

## Before `native` becomes a server default

`@homi/search` offers the daily term only where `counts.rent_daily > 0` (`availability.ts`), so zero counts hide
daily rent. The counts have to come from the listings by then.

The longer list of WP-97 adds conditions of its own: the section of the same name in `WP-97-all-regions-data.md`.
