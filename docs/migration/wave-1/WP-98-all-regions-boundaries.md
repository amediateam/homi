# WP-98 — boundaries of every region

Depends on: WP-97. Decisions: DEC-79, DEC-155.

## Work

- Extend `scripts/geo/boundaries-map.json` and rebuild `backend/resources/geo/boundaries-uz.geojson` from
  OpenStreetMap (`docs/infrastructure/geo-boundaries.md`).
- Check how the file size and `PostgisPlaceLookup` hold up with the whole country.

## Done

- Every code of the reference has a boundary (`php artisan launch:check`, row 12, on the `native` driver).
