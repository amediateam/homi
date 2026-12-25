# Boundaries of Uzbekistan

`boundaries-uz.geojson` holds the country, the cities and the districts of the owner cabinet's place picker (DEC-79).
It is generated: never edit it by hand. Why this source, how to rebuild it and what is open:
`docs/infrastructure/geo-boundaries.md`.

|                      |                                                                                                                                                                                |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Source               | OpenStreetMap through the Overpass API: 219 relations and 3 closed ways (`osm_relation` or `osm_way` of each feature)                                                          |
| Date of the data     | 2026-12-25T21:09:21Z                                                                                                                                                           |
| Changes made by HOMI | ways joined into polygons, simplified with a tolerance of 5 m, rounded to 5 decimals, HOMI codes added (`scripts/geo/build_boundaries.py`, `scripts/geo/boundaries-map.json`)  |
| Licence              | Open Data Commons Open Database License (ODbL) 1.0, <https://opendatacommons.org/licenses/odbl/1-0/>. It covers this file and every copy of it, not the rest of the repository |
| Attribution          | © OpenStreetMap contributors, linked to <https://www.openstreetmap.org/copyright>                                                                                              |
| Content              | 1 country, 15 cities and regions, 206 towns and districts: every code of HOMI’s reference data (`resources/reference/reference.json`) and no other                             |
| Not in the file      | `namangan`, `kokand` and `fergana` as cities of their own, which the bot’s texts name: in the reference they are towns of their regions (`namangan`, `qoqon`, `fargona`)       |
| Size                 | 3 682 658 bytes                                                                                                                                                                |

Load it from `backend/`, on PostgreSQL with PostGIS, where the reference runs on the `native` driver:

```bash
php artisan geo:load-boundaries resources/geo/boundaries-uz.geojson \
  --source="OpenStreetMap, 2026-12-25T21:09:21Z" \
  --licence="ODbL 1.0, https://opendatacommons.org/licenses/odbl/1-0/" \
  --attribution="© OpenStreetMap contributors, https://www.openstreetmap.org/copyright"
```

The synthetic file of the tests is another one: `resources/fixtures/geo/boundaries.test.geojson`.
