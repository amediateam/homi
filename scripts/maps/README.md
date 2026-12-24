# The basemap file

`build-map.sh` cuts Uzbekistan out of a dated public [Protomaps](https://docs.protomaps.com/basemaps/downloads) build of OpenStreetMap: one `uzbekistan-<date>.pmtiles`, tile schema version 4, zoom 0–15. The Mini App reads it (`frontend/app/features/map/`) when `GET /reference` names its address. Building, uploading, switching and going back: `docs/infrastructure/cdn.md` "Basemap file".

## The area

A box, west 55.0, south 36.5, east 74.2, north 46.6: the country and about one degree around it. Sizes of the build of 2026-12-24, zoom 0–15, as `pmtiles extract` reports them (the file itself has 719 444 449 bytes):

| Area | Size |
|---|---|
| **The box with a margin of about 1° (used)** | **717 MB** |
| The box without a margin (55.9, 37.1, 73.2, 45.7) | 601 MB |
| The country's outline with 0.5° around it | 406 MB |
| The used box, zoom 0–14 | 356 MB |

- **Why a box.** The visitor downloads only the ranges of the tiles on the screen, so a smaller file saves disk space and nothing else. An outline needs a region file and a tool to widen it, and its edge is irregular: about 50 km past the border the neighbours would be cut off along it.
- **What the margin covers.** In the reference data a city opens at zoom 12 and the Tashkent region at zoom 9 (Leaflet's scale). The widest of these, the region in a window of 1920 px, is 5.3° wide and ends at 72.5° E, inside the box. Below zoom 8 the tiles reach further: at 5 the file covers 45–78.7° E and 32–48.9° N.
- **What it cannot cover.** The map has no `maxBounds` and no `minZoom`, so a visitor can still drag or zoom out past the box and sees the plain background there. It is not an error: a missing tile does not move the app to the OpenStreetMap raster.

If the area changes, build from another date: a published name never gets other bytes.

## Licence and credit

| Data | Licence | What it asks for |
|---|---|---|
| OpenStreetMap | [ODbL 1.0](https://opendatacommons.org/licenses/odbl/1-0/) | a visible «© OpenStreetMap» on the map, linked to `openstreetmap.org/copyright` |
| Protomaps build | published as an ODbL Produced Work; the unmodified tiles may keep the name | a credit is requested, not required |
| Natural Earth (land at low zooms) | public domain | nothing |
| `landcover` layer (zoom 0–7): ESA WorldCover | [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) | a credit, if the layer is shown |

Sources: the [README](https://github.com/protomaps/basemaps#licensing-and-attribution-guidelines) and [LICENSE_DATA.md](https://github.com/protomaps/basemaps/blob/main/LICENSE_DATA.md) of `protomaps/basemaps`, read on 2026-12-24.

The app shows «© OpenStreetMap · Protomaps» on this file, both names linked (`MapAttribution.tsx`). That is right for the first three rows. **Open:** both engines draw `landcover` when the map is zoomed far out (not in lite mode), and the app names ESA WorldCover nowhere. Either the credit is added or the layer is no longer drawn.

The CLI, [go-pmtiles](https://github.com/protomaps/go-pmtiles), is BSD-3-Clause; it is downloaded when the script runs and is not part of the repository.
