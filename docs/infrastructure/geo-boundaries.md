# Boundaries of the place picker

Where the city and district boundaries of the owner cabinet come from (DEC-79, Q-DATA-051), and how they are built,
loaded and updated on staging and production.

**State (2026-12-24): candidate chosen, final match after the service key.** The file is in the repository. It has
not been loaded into any database yet, and its codes were compared with the reference fixtures, not with the live
reference.

The boundaries answer two questions: which city and district a point lies in (`GET /owner/place`), and whether an
owner's point lies inside the country and the chosen city (`PostgisPlaceLookup`). Without them every point is refused.

## The choice: OpenStreetMap

| | OpenStreetMap | geoBoundaries (gbOpen) | OCHA COD-AB (HDX) | Natural Earth |
|---|---|---|---|---|
| Licence | ODbL 1.0 | per file: country and regions ODbL 1.0 (OpenStreetMap data of 2017), districts CC BY 3.0 IGO | CC BY 3.0 IGO | public domain |
| Credit required | yes, with a link to the licence information | yes, as the licence of each file asks | yes | no |
| Share-alike | yes, for the boundary data | yes for the ODbL files | no | no |
| Finest level | districts; city borders drawn along streets | districts | districts | regions (Admin 1), no districts |
| Points on the borders of the Tashkent districts | about 6 700 (12 districts) | not counted | about 1 300 (11 districts) | — |
| Yangihayot | yes | no (11 districts) | no (11 districts) | no |
| Date | live; taken 2026-12-24 | districts 2020, country 2017 | 2026-01-06, published 2026-12-18 | version 5.1.1 |
| Known places in the right Tashkent district | 344 of 363 | 55 of 363 | 55 of 363 | — |

The last row is a test with the 363 places that Wikidata assigns to one of the 11 older districts and gives
coordinates for. In COD-AB and geoBoundaries most district administrations fall into a neighbouring district (Uchtepa's
into Shaykhantahur, for example), so these two files cannot place an address inside Tashkent, whatever their licence.
Of the 19 misses of OpenStreetMap, 9 lie within 150 m of the expected district and 9 more within 900 m; one is a long
street with a single point. Which side is right was not checked for each.

Not usable: GADM forbids commercial use without permission. Not checked: the city's own portal
(`opendata.tashkent.uz`, the legacy source, BR-API-053) did not answer over TLS on 2026-12-24.

OpenStreetMap is the only source with the current districts at street precision, so its share-alike is accepted.

Licence pages, read on 2026-12-24:
[OpenStreetMap copyright](https://www.openstreetmap.org/copyright),
[ODbL 1.0](https://opendatacommons.org/licenses/odbl/1-0/),
[attribution guideline](https://osmfoundation.org/wiki/Licence/Attribution_Guidelines),
[geocoding guideline](https://osmfoundation.org/wiki/Licence/Community_Guidelines/Geocoding_-_Guideline),
[licence FAQ](https://osmfoundation.org/wiki/Licence/Licence_and_Legal_FAQ),
[geoBoundaries API](https://www.geoboundaries.org/api/current/gbOpen/UZB/ADM2/),
[COD-AB Uzbekistan](https://data.humdata.org/dataset/cod-ab-uzb),
[CC BY 3.0 IGO](https://creativecommons.org/licenses/by/3.0/igo/legalcode),
[Natural Earth terms](https://www.naturalearthdata.com/about/terms-of-use/),
[GADM licence](https://gadm.org/license.html).

## What the licence means for HOMI

This is a reading of the pages above, not legal advice; the developer confirms it.

- **The table is private, the picker is not.** Use inside one organisation triggers nothing (ODbL 4.5 c). But owners
  see answers made from the table, and the geocoding guideline calls that public use. So the credit is required.
- **Share-alike reaches the boundaries only.** HOMI simplified them and added codes, so `geo_boundaries` is a modified
  copy. If someone who uses the picker asks for it, HOMI gives the GeoJSON file, or the script and the map that made
  it, under the ODbL, free of charge (ODbL 4.6). Listings, users and all other tables stay HOMI's (ODbL 4.5 a).
- **Stored answers are free.** The city and district codes on a listing are single geocoding results. The guideline
  allows storing them beside other data, as long as they are not collected to rebuild the boundaries.
- **The file carries its notice.** Whoever passes `boundaries-uz.geojson` on keeps the licence and the credit. They
  stand in the file and in `backend/resources/geo/README.md`.

**The credit in the picker.** The place picker already shows «© OpenStreetMap» with the required link, because its
basemap is OpenStreetMap too: `MapAttribution` in `frontend/app/features/owner/place/PlacePicker.tsx`, chosen by
`attributionOf` (`frontend/app/features/map/tiles.ts`). That covers the boundaries, and nothing has to change now. The
credit is missing only for the basemap `none`, when the reference data did not load; the picker cannot name a district
then either. If the basemap ever stops being OpenStreetMap, `PlacePicker.tsx` needs its own credit for the boundaries.
The text of `--attribution` is stored with the rows and is not sent to the client.

## What the file contains

21 features, 639 232 bytes: the country `uz`; the cities `tashkent`, `tashkent_region`, `andijan`; the 12 districts of
Tashkent; `chirchiq`, `olmaliq`, `qibray`, `toshkent_tumani`, `zangiota` of the region. These are exactly the codes of
the reference fixtures.

`scripts/geo/boundaries-map.json` ties each OpenStreetMap relation to a HOMI code, in three groups:

| Group | Content | Written to the file |
|---|---|---|
| `features`, status `reference` | codes of the reference fixtures | always |
| `features`, status `candidate` | `namangan`, `kokand`, `fergana`: HOMI's texts use them, no reference answer has shown them yet | only with `--with-candidates` |
| `without_code` | 17 more districts of the region, and Yangi Toshkent: relation known, code unknown | never |

The loader refuses the whole file for one unknown code, so a guessed code would block everything.

## Build

The script needs Python 3.9 or newer and nothing else. It downloads nothing. From the repository root:

```bash
raw="$(mktemp -d)"
python3 scripts/geo/build_boundaries.py query > "$raw/query.txt"
curl -sS --fail -A "generic-client/1.0" -o "$raw/boundaries.json" \
  --data-urlencode "data@$raw/query.txt" https://overpass-api.de/api/interpreter
python3 scripts/geo/build_boundaries.py build "$raw/boundaries.json" backend/resources/geo/boundaries-uz.geojson
```

`query` prints one Overpass query for every relation of the map: `relation(id:…); out geom;`. The raw file is about
4.5 MB and stays out of the repository. The public server sometimes answers 502 or 504: wait and repeat.

The script joins the ways of a relation into rings, simplifies them with a tolerance of 5 m (`--tolerance`), rounds to
5 decimals (about 1 m) and writes multipolygons. Each way is simplified once and its junctions stay in place, so
neighbouring districts keep one common border. It writes nothing when:

- a mapped relation is missing, or a relation or a code is mapped twice;
- a ring is open or empty, or crosses or touches itself;
- a district leaves the bounding box of its city, or a city that of the country.

At the end it prints the area of every feature and how much of a city its districts cover.

## Load on staging and production

The production track runs these on the host as `www-data`, after the deploy that carries the file. PostGIS and the
migrations of WP-84 must be there (`docs/migration/wave-1/WP-84-owner-listings-native.md`, "Handoff"). Staging first:

```bash
cd /var/www/staging.homi.uz/backend        # production: /var/www/homi.uz/backend
runuser -u www-data -- php artisan geo:load-boundaries resources/geo/boundaries-uz.geojson \
  --source="OpenStreetMap, 2026-12-24T13:10:20Z" \
  --licence="ODbL 1.0, https://opendatacommons.org/licenses/odbl/1-0/" \
  --attribution="© OpenStreetMap contributors, https://www.openstreetmap.org/copyright"
```

The answer is `21 boundaries loaded.` A load replaces all rows in one transaction; loading the previous file is the
way back. `Codes not in the reference, nothing loaded: …` names what to correct in the map: the command compares with
the reference of that environment, the live one on the `legacy` driver.

After the load the command lists the opposite case, the cities and districts of the reference without a boundary, and
still exits 0. A district then stays empty in the picker; **a city without a boundary refuses every point**, so an owner
cannot publish there: draw it before the cabinet opens. `php artisan launch:check` row 12 fails while the country or a
city of the reference has none, so it also notices a city that legacy adds later.

Then check that PostGIS accepts every shape, with no row as the right answer:

```sql
select kind, city_code, code, ST_IsValidReason(geom) from geo_boundaries where not ST_IsValid(geom);
```

And look at a few points in the picker. The district administrations answered as follows on 2026-12-24 (the lookup of
`PostgisPlaceLookup` repeated in Python on the file):

| Point (lat, lon) | Answer |
|---|---|
| 41.2338, 69.3359 | `bektemir` |
| 41.2782, 69.2059 | `chilonzor` |
| 41.2963, 69.2845 | `mirobod` |
| 41.3202, 69.3066 | `mirzo_ulugbek` |
| 41.3371, 69.2403 (Hazrati Imom) | `olmazor` |
| 41.2204, 69.2251 | `sergeli` |
| 41.3227, 69.2619 | `shayxontohur` |
| 41.2943, 69.1770 | `uchtepa` |
| 41.2994, 69.2487 | `yakkasaroy` |
| 41.2030, 69.2181 | `yangihayot` |
| 41.2868, 69.3041 | `yashnobod` |
| 41.3300, 69.2844 | `yunusobod` |
| 41.3859, 69.4595 | `tashkent_region`, `qibray` |
| 41.2400, 69.4200 (Yangi Toshkent) | `tashkent`, no district |
| 41.4600, 69.1700 (Saryagash, Kazakhstan) | outside the country |

## Update

Boundaries change rarely; look once a year and after a news item about a new district.

1. Correct `scripts/geo/boundaries-map.json` if a relation or a code changed.
2. Build again and read the printed summary next to the old one: a district whose area jumped was edited in
   OpenStreetMap, look at it before loading. Anybody can edit the source.
3. Put the new date and size into `backend/resources/geo/README.md` and into the load command here.
4. Merge, deploy, load on staging, then on production.

## Open

- **Final match with the live reference.** It needs the service key. Then: compare every city and district code, move
  the confirmed ones to status `reference`, rebuild. Until `namangan`, `kokand` and `fergana`
  are in the file, owners there cannot publish. The bot audit counts 22 districts in the Tashkent region; the map holds
  a relation for all 22, five of them with a code.
- **Yangi Toshkent** (relation 17389398, since 2024) is the 13th district of Tashkent in OpenStreetMap, 196 km² or
  31 % of the city's area. The boundary file has no code for it yet: a point there gets the city without a district. With it the
  districts cover 100 % of the city. The developer decided on 2026-12-26 (WP-97): it is `yangi_toshkent`, a district of
  `tashkent`; WP-98 puts it into the map. Its administrative status is open until 2027
  (`backend/resources/reference/README.md`).
- **What `andijan`, `namangan` and `fergana` cover.** The map takes the cities. The legacy bot lists 15, 13 and 17
  districts for them (BR-BOT-026), more than a city has, so legacy may mean the regions. If so, an owner outside the
  city border is refused today. The regions are the relations 178016, 178017 and 178018; `kokand` inside Fergana region
  would still win, because the smaller city answers.
- **The licence** is confirmed by the developer on 2026-12-24: the credit, and handing out the boundary file on request.
- **Nothing was loaded into PostgreSQL yet.** The checks above ran on the file only.
