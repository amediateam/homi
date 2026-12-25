# WP-97 — every region in the reference data

Depends on: WP-96. Decision: DEC-155.

## Work

- Thirteen region entries (twelve viloyats and Karakalpakstan) with their towns and districts, in ru, uz and en, in
  the data file of WP-96. Data only.
- The list comes from an official or openly licensed source, named in the file.
- The Uzbek and Russian names go to the developer's text review.

## Done

- Every first-level unit is in `GET /reference` of the `native` driver; the existing codes are unchanged.
- The city pickers of the Mini App and the bot stay usable with the longer list.

## As built

- `backend/resources/reference/reference.json`: 15 entries (the two cities, twelve viloyats, Karakalpakstan) and 206
  towns and districts. Source, naming rules, deviations and what changed after the source's edition:
  `backend/resources/reference/README.md`. The rows that were there did not change.
- The stub fixtures keep their three cities; `ReferenceDataTest` holds the rules of the data.
- Bot: the city buttons stand two per row when there are more than six cities; the area hints name the chosen region or
  city, where they said «Ташкентская область» for every region and «Коканд» for every city without districts. The hint
  of a region now says «города и районы», not «районы области», which is wrong for Karakalpakstan.
- Mini App: the caption over a region's chips says «Города и районы (необязательно):» for the same reason
  (`sheet.districtsRegion` of the `homi` layer).

## The developer's review, 2026-12-26

- The ru and uz names and the new uz texts are approved.
- Yangi Toshkent is added as a district of the city of Tashkent; its open status is in the data's `README.md`.
- The Samarkand district stays.

## Checked while building

- The Mini App with both methods on `native` (the local e2e runner, SQLite): the first-launch page and the city sheet
  show 15 rows and scroll; a region is saved, its feed is the empty state with the radar offer, its filters show its
  chips.
- Not changed, and longer now: the welcome of `/start` names all 15 entries, the query parser's prompt lists all 206
  codes, and the welcome counters make 90 calls a run
  instead of the 18 of three cities, about 45 s of the job's 80 s on a paced driver.
- The bot's keyboard was checked with the test harness, not in a Telegram client: two long names share a row there.

## Before `native` becomes a server default

- The nearest region by the centres is wrong for 42 of the 187 towns and districts checked (KI-96). WP-98 has the
  boundaries to fix it from.
- The city of Andijan is an entry of its own, so «Андижанская область целиком» finds nothing in the city, and neither the
  bot nor the Mini App says so. Either both say it, or a search of the region takes the city in: the developer decides.
- The bot offers no amounts at the budget step for a city without price presets of its own, so for all twelve new
  regions; the Mini App offers the common ones.
- The golden phrases (`resources/fixtures/llm/phrases.json`) are written for the stub's three cities: `ru-02` and `uz-03`
  expect Samarkand to be an unknown place, so `llm:benchmark` counts a right answer as a failure on `native`, and no
  phrase names a new region.
- The status of Yangi Toshkent, once more: a district of the city, a city of its own, or a part of the region.
- `launch:check` row 12 fails on `native` until WP-98 has drawn the twelve new regions.
