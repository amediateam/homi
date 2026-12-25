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

## To check while building

- What the city list, the first-launch picker and the radar wizard show for a city with no listings.
- What the stored rate answers before the first successful fetch.

## Done

- The cross-driver contract tests (`backend/tests/Feature/Contract`) pass with `native`.
- Tests of the rate command: success, failure, implausible value.
- An independent review of the diff (rule 8).

## Before `native` becomes a server default

`@homi/search` offers the daily term only where `counts.rent_daily > 0` (`availability.ts`), so zero counts hide
daily rent. The counts have to come from the listings by then.
