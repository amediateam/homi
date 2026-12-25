# Developer's decision of 2026-12-25: the cities of the launch

Asked with which cities HOMI launches, the developer chose «Все области Узбекистана».

## DEC-155

HOMI's reference data covers every first-level unit of Uzbekistan: Tashkent city, the twelve viloyats and
Karakalpakstan.

What the main session settled itself, from what the repository already does:

- A region is a city entry with `is_region = true` and its towns and districts as its `districts`, as
  `tashkent_region` is today. `tashkent` and `andijan` stay city entries. The existing codes do not change.
- HOMI defines the codes: neither `telegram.uz` nor `geo.uz` has a national vocabulary.
- Boundaries come from OpenStreetMap, as before (DEC-79, `docs/infrastructure/geo-boundaries.md`).
- The dollar rate is the Central Bank's (`https://cbu.uz/uz/arkhiv-kursov-valyut/json/`, read on 2026-12-25). No
  terms of use were found on its pages (`UNVERIFIED`).

## The packages

| Package | What |
|---|---|
| WP-96 | reference data in HOMI's database, the `native` driver, the daily rate; proven on today's three entries |
| WP-97 | the rows and names of every region, data only |
| WP-98 | the boundaries of every region |

A region that no collector covers shows an empty feed.
