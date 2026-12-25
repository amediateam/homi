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
