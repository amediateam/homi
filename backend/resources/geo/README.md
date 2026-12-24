# Boundaries of Uzbekistan

`boundaries-uz.geojson` holds the country, the cities and the districts of the owner cabinet's place picker (DEC-79).
It is generated: never edit it by hand. Why this source, how to rebuild it and what is open:
`docs/infrastructure/geo-boundaries.md`.

|                      |                                                                                                                                                                                                                                                                              |
| -------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Source               | OpenStreetMap, 42 administrative relations through the Overpass API; the file uses 21 of them (`osm_relation` of each feature)                                                                                                                                               |
| Date of the data     | 2026-12-24T13:10:20Z                                                                                                                                                                                                                                                         |
| Changes made by HOMI | ways joined into polygons, simplified with a tolerance of 5 m, rounded to 5 decimals, HOMI codes added (`scripts/geo/build_boundaries.py`, `scripts/geo/boundaries-map.json`)                                                                                                |
| Licence              | Open Data Commons Open Database License (ODbL) 1.0, <https://opendatacommons.org/licenses/odbl/1-0/>. It covers this file and every copy of it, not the rest of the repository                                                                                               |
| Attribution          | © OpenStreetMap contributors, linked to <https://www.openstreetmap.org/copyright>                                                                                                                                                                                            |
| Content              | 1 country, 3 cities (`tashkent`, `tashkent_region`, `andijan`), 17 districts (12 of Tashkent, 5 of the region)                                                                                                                                                               |
| Not in the file      | the cities `namangan`, `kokand` and `fergana`, whose codes no reference answer has confirmed, and 18 districts whose HOMI code is unknown (17 of the region, and Yangi Toshkent): an owner cannot publish in those cities, and an address in those districts has no district |
| Size                 | 639 232 bytes                                                                                                                                                                                                                                                                |

Load it from `backend/`, on PostgreSQL with PostGIS:

```bash
php artisan geo:load-boundaries resources/geo/boundaries-uz.geojson \
  --source="OpenStreetMap, 2026-12-24T13:10:20Z" \
  --licence="ODbL 1.0, https://opendatacommons.org/licenses/odbl/1-0/" \
  --attribution="© OpenStreetMap contributors, https://www.openstreetmap.org/copyright"
```

The synthetic file of the tests is another one: `resources/fixtures/geo/boundaries.test.geojson`.
