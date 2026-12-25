# WP-98 — boundaries of every region

Depends on: WP-97. Decisions: DEC-79, DEC-155.

## Work

- Extend `scripts/geo/boundaries-map.json` and rebuild `backend/resources/geo/boundaries-uz.geojson` from
  OpenStreetMap (`docs/infrastructure/geo-boundaries.md`).
- Check how the file size and `PostgisPlaceLookup` hold up with the whole country.
- Give the location row of the Mini App something better than the centres of the regions (KI-96), for example a centre
  per town and district taken from the boundaries. The position stays on the device, and `districts[]` of the contract
  has no centre today.

## Known from WP-97 (OpenStreetMap, read on 2026-12-25)

- Every district of the reference has a relation of `admin_level` 6. Karakalpakstan is `admin_level` 3 (196241), the
  city of Namangan 5.
- No administrative relation was found for the cities of Jizzakh, Termez, Urgench, Khiva and Shirin. Termez has a
  `place` relation (15352026).
- The Samarkand district is still drawn (15589850, last edited in January 2026), although its abolition was reported in
  August 2026.
- The `candidate` cities `namangan`, `kokand` and `fergana` of `boundaries-map.json` are towns of their regions now:
  `namangan`, `qoqon`, `fargona`. The 17 districts of the Tashkent region without a code have one, and so
  has Yangi Toshkent (17389398): `yangi_toshkent`, a district of `tashkent`. `BoundaryDatasetTest` expects its point
  without a district until then.
- The point of the city of Andijan belongs to `andijan`: the smaller city answers.

## Done

- Every city and region of the reference has a boundary (`php artisan launch:check`, row 12, on the `native` driver), and
  every town and district too: row 12 does not look at those, `geo:load-boundaries` names the missing ones.

## As built

- `boundaries-map.json` has an element for every code of the reference data, 219 relations and 3 closed ways; the build
  script takes a closed way too. `boundaries-uz.geojson` has 222 features and 3.7 MB at the tolerance it had before (5 m).
- The five towns without a boundary of their own take another outline of OpenStreetMap: the list, and what that means for
  an address at their edge, is in `docs/infrastructure/geo-boundaries.md`.
- **KI-96:** the location row looks the position up in coarse outlines of the regions on the device
  (`frontend/app/features/city/regionAt.ts`, 15.7 kB gzipped, loaded on the tap). Centres of the districts, which this
  specification gave as an example, were measured first: they still missed 5.7 to 8.2 % of the settlements, against 0.06 %
  of the outlines, and would have needed a column and a change of the contract. A town within 16 km still wins, and the
  distances still decide where the outlines say nothing. When the outlines do not load, only a town within 16 km is
  picked; otherwise the row asks to choose from the list. This replaces the second step of the legacy rule BR-APP-056.
- Accepted: an app left open over a deploy cannot load the outlines of its old build, so the row asks to choose from the
  list until the next navigation, which loads the new build. A reload at the tap would lose an open filter form.
- **The row changes for users at once, on the three cities of the stub too:** of 9 326 settlements 96 get another answer.
  78 in the far parts of the Tashkent region now get the region: 58 of them, around Bekabad in the south and in the
  mountains of the north-east, got "no city near you", 20 in the south got the city of Tashkent. 18 at the edge of the
  city of Tashkent, more than 16 km from its centre, now get the city instead of the region.
- «О приложении» names OpenStreetMap, whose data now answers on a screen without a map («Карта и границы областей»,
  «Xarita va viloyat chegaralari», "Map and region boundaries"; approved by the developer on 2026-12-26).
- `PostgisPlaceLookup` and the loader did not change. `BoundaryDatasetTest` and `BoundaryFileTest` run on the `native`
  reference.

## Checked while building

- PostGIS calls every shape valid, every district lies in its region (`BoundaryDatasetTest`), and nothing of the reference
  is without a boundary.
- The load on a developer's machine: 0.75 s with `memory_limit=128M`. `at()` and `inside()` together over 603 points:
  1.2 ms in the middle, 2.9 ms at the 95th percentile.

## Handoff — production track

`reference:load`, then `source.reference` on `native`, then `geo:load-boundaries` with the command of
`docs/infrastructure/geo-boundaries.md`. The file does not load on another driver, so from now on the
owner cabinet of any server waits for the `native` reference: without boundaries no owner can publish.
