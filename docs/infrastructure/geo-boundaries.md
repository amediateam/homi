# Boundaries of the place picker

Where the city and district boundaries of the owner cabinet come from (DEC-79, Q-DATA-051), and how they are built,
loaded and updated on staging and production.

**State (2026-12-26): the whole country, WP-98.** The file is in the repository and carries the codes of HOMI's own
reference data. No server's database has it yet: it loads only where the reference runs on the `native` driver
("Load on staging and production").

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
- **The outlines of the Mini App are public.** `regionOutlines.json` goes to every phone that taps the location row, so it
  is a modified copy given to the public: it is under the ODbL itself, says so in its first lines, and the script, the map
  and this page say how it was made.
- **The file carries its notice.** Whoever passes `boundaries-uz.geojson` on keeps the licence and the credit. They
  stand in the file and in `backend/resources/geo/README.md`.

**The credit in the picker.** The place picker already shows «© OpenStreetMap» with the required link, because its
basemap is OpenStreetMap too: `MapAttribution` in `frontend/app/features/owner/place/PlacePicker.tsx`, chosen by
`attributionOf` (`frontend/app/features/map/tiles.ts`). That covers the boundaries, and nothing has to change now. The
credit is missing only for the basemap `none`, when the reference data did not load; the picker cannot name a district
then either. If the basemap ever stops being OpenStreetMap, `PlacePicker.tsx` needs its own credit for the boundaries.
The text of `--attribution` is stored with the rows and is not sent to the client.

## What the file contains

222 features, 3 682 658 bytes (1.1 MB gzipped): the country `uz`; the 15 cities and regions and the 206 towns and
districts of the reference data (`backend/resources/reference/reference.json`), no other code.

`scripts/geo/boundaries-map.json` ties each OpenStreetMap relation, or closed way, to a HOMI code:

| Group | Content | Written to the file |
|---|---|---|
| `features`, status `reference` | every code of the reference data | always |
| `features`, status `candidate` | none today; for a code the reference does not have yet | only with `--with-candidates` |
| `without_code` | Davlatobod and Yangi Namangan, districts inside the city of Namangan, which the reference leaves out | never |

The loader refuses the whole file for one unknown code, so a new code goes into the reference data first.

**Five towns have no administrative boundary in OpenStreetMap at the district level.** Their outline is another one:

| Town | Element | What it is |
|---|---|---|
| `jizzax` | way 173931100 | a `place` outline, exactly the hole in the Sharof Rashidov district |
| `termiz` | relation 15352026 | a `place` outline inside the Termez district |
| `urganch` | relation 23091941 | an administrative boundary of level 8 inside the Urgench district |
| `xiva` | way 110260748 | the built-up area inside the Khiva district |
| `shirin` | way 140375240 | the built-up area, on both sides of the border of the Boyovut and Xovos districts |

A point in one of the last four is in both the town and a district, and the smaller one answers, so an address at the
edge of such a town can get the district. The districts of a region therefore cover up to 100.7 % of it.

### The coarse outlines of the Mini App

`frontend/app/features/city/regionOutlines.json` holds the 15 cities and regions alone, simplified to 500 m: 43 623 bytes,
15.7 kB gzipped. The location row of the city list loads it on a tap and finds the region on the device, so the position
is never sent (KI-96). It comes from the same raw file, by `--outlines`. It names the region of 8 640 of 8 645 settlements
of OpenStreetMap that lie more than 16 km from Tashkent and Andijan; the five others are next to a border. The nearest
regional centre, the rule before it, missed 1 918. Both figures compare with the same OpenStreetMap boundaries, so they
say what the coarse shape loses, not whether OpenStreetMap is right. Within 16 km of Tashkent and Andijan the city
answers, as before (BR-APP-056).

The file is public with the app, so it carries the notice of the licence, and «О приложении» names OpenStreetMap with the
link to its licence page.

## Build

The script needs Python 3.9 or newer and nothing else. It downloads nothing. From the repository root:

```bash
raw="$(mktemp -d)"
python3 scripts/geo/build_boundaries.py query > "$raw/query.txt"
curl -sS --fail -A "generic-client/1.0" -o "$raw/boundaries.json" \
  --data-urlencode "data@$raw/query.txt" https://overpass-api.de/api/interpreter
python3 scripts/geo/build_boundaries.py build "$raw/boundaries.json" backend/resources/geo/boundaries-uz.geojson \
  --outlines frontend/app/features/city/regionOutlines.json
```

`query` prints one Overpass query for every relation and way of the map. The raw file is about 14 MB and stays out of the
repository. The public server sometimes answers 502 or 504: wait and repeat.

The script joins the ways of a relation into rings, simplifies them with a tolerance of 5 m (`--tolerance`), rounds to
5 decimals (about 1 m) and writes multipolygons. Each way is simplified once and its junctions stay in place, so
neighbouring districts keep one common border. With 10 m the file would have 3.1 MB, with 20 m 2.4 MB; 5 m stays, because
the borders inside Tashkent run along streets. It writes nothing when:

- a mapped element is missing, or an element or a code is mapped twice;
- a ring is open or empty, or crosses or touches itself;
- a district leaves the bounding box of its city, or a city that of the country.

At the end it prints the area of every feature and how much of a city its districts cover.

## Load on staging and production

**Order: `reference:load` (the deploy runs it), then `source.reference` on `native` (`php artisan sources:set`), then this
load.** On any other driver the reference has fewer codes and the command refuses the file. Between the switch and the load
an owner can publish nowhere, so the cabinet stays closed until then. What has to happen before the switch:
`docs/migration/wave-1/WP-97-all-regions-data.md`, "Before `native` becomes a server default".

The production track runs these on the host as `www-data`, after the deploy that carries the file. PostGIS and the
migrations of WP-84 must be there (`docs/migration/wave-1/WP-84-owner-listings-native.md`, "Handoff"). Staging first:

```bash
cd /var/www/staging.homi.uz/backend        # production: /var/www/homi.uz/backend
runuser -u www-data -- php artisan geo:load-boundaries resources/geo/boundaries-uz.geojson \
  --source="OpenStreetMap, 2026-12-25T21:09:21Z" \
  --licence="ODbL 1.0, https://opendatacommons.org/licenses/odbl/1-0/" \
  --attribution="© OpenStreetMap contributors, https://www.openstreetmap.org/copyright"
```

The answer is `222 boundaries loaded.` and `Every city and district of the reference has a boundary.` On a developer's
machine it took under a second and stayed below a `memory_limit` of 128 MB; the table has 3.3 MB, and the lookup of a
point took 1 ms in the middle and 3 ms at the 95th percentile. A load replaces all rows in one transaction; loading the
previous file is the way back. `Codes not in the reference, nothing loaded: …` names what to correct in the map: the
command compares with the reference of that environment.

After the load the command lists the opposite case, the cities and districts of the reference without a boundary, and
still exits 0. A district then stays empty in the picker; **a city without a boundary refuses every point**, so an owner
cannot publish there: draw it before the cabinet opens. `php artisan launch:check` row 12 fails while the country or a
city of the reference has none, so it also notices a city that the reference adds later.

Then check that PostGIS accepts every shape, with no row as the right answer:

```sql
select kind, city_code, code, ST_IsValidReason(geom) from geo_boundaries where not ST_IsValid(geom);
```

And look at a few points in the picker. The district administrations answered as follows on 2026-12-24 (the lookup of
`PostgisPlaceLookup` repeated in Python on the file); `BoundaryDatasetTest` asks PostGIS for towns of the regions too:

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
| 41.2400, 69.4200 (Yangi Toshkent) | `tashkent`, `yangi_toshkent` |
| 41.4600, 69.1700 (Saryagash, Kazakhstan) | outside the country |

## Update

Boundaries change rarely; look once a year and after a news item about a new district.

1. Correct `scripts/geo/boundaries-map.json` if a relation or a code changed.
2. Build again and read the printed summary next to the old one: a district whose area jumped was edited in
   OpenStreetMap, look at it before loading. Anybody can edit the source.
3. Put the new date and size into `backend/resources/geo/README.md`, `BoundaryDatasetTest` and the load command here.
4. Merge, deploy, load on staging, then on production.

## Open

- **Yangi Toshkent** (relation 17389398) is in the file as `yangi_toshkent`, a district of `tashkent` (WP-97). Its
  administrative status is open until 2027 (`backend/resources/reference/README.md`).
- **The Samarkand district** (relation 15589850) is drawn as it was before the abolition the press reported in August 2026.
- **`namangan`, `kokand` and `fergana`** are names of the bot's texts and no cities of the reference: the towns stand in
  their regions as `namangan`, `qoqon` and `fargona`.
- **The licence** is confirmed by the developer on 2026-12-24: the credit, and handing out the boundary file on request.
- **No server has the file yet.** `BoundaryDatasetTest` loads it into PostGIS in CI.
