#!/usr/bin/env python3
"""build_boundaries — OpenStreetMap relations to the GeoJSON of `php artisan geo:load-boundaries`.

Reads the answer of an Overpass query (`out geom`) and scripts/geo/boundaries-map.json, joins the
member ways into rings, simplifies, rounds, checks and writes one FeatureCollection. It downloads
nothing: `query` prints the query to send. Commands and the choice of the source:
docs/infrastructure/geo-boundaries.md.

A way is simplified once, whoever uses it, and the points where ways meet never move, so two
neighbouring districts keep one common border without gaps.

`--outlines` also writes the cities and regions alone, in a few hundred points each, for the
Mini App's location row, which looks the position up on the device.

Exit codes: 0 — written; 1 — the data or the map is wrong, nothing written; 2 — usage error.
Stdlib only.
"""
from __future__ import annotations

import argparse
import json
import math
import sys
from pathlib import Path
from typing import Dict, List, Set, Tuple

MAP_FILE = Path(__file__).resolve().with_name("boundaries-map.json")

KINDS = ("country", "city", "district")
STATUSES = ("reference", "candidate")
SCALE = 100_000  # five decimals, about 1.1 m; coordinates are integers of this unit after rounding
METRES_PER_DEGREE = 111_320
GRID = 1_000  # cell of the crossing check, in units of SCALE (0.01 degree)
OUTLINE_TOLERANCE = 500.0  # metres
OUTLINE_SCALE = 1_000  # three decimals, about 110 m

LICENCE = "Open Data Commons Open Database License (ODbL) 1.0"
LICENCE_URL = "https://opendatacommons.org/licenses/odbl/1-0/"
ATTRIBUTION = "© OpenStreetMap contributors"
ATTRIBUTION_URL = "https://www.openstreetmap.org/copyright"

Point = Tuple[float, float]  # lon, lat in degrees
Cell = Tuple[int, int]  # lon, lat in units of 1 / SCALE
Ring = List[Cell]
Polygon = List[Ring]


class BoundaryError(Exception):
    """The data or the map cannot give a file the loader would accept."""


# --- the map -----------------------------------------------------------------------------------


def read_json(path: Path) -> dict:
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except OSError as error:
        raise BoundaryError(f"cannot read {path}: {error.strerror}") from error
    except ValueError as error:
        raise BoundaryError(f"{path} is not JSON (an Overpass error page?): {error}") from error
    if not isinstance(data, dict):
        raise BoundaryError(f"{path} is not a JSON object")
    return data


def mapped_features(mapping: dict, with_candidates: bool) -> List[dict]:
    """The features to write; a code or a relation that stands twice in the map is an error."""
    codes: Set[tuple] = set()
    sources: Set[Tuple[str, int]] = set()
    for feature in mapping["features"]:
        key = (feature["kind"], feature.get("city_code"), feature["code"])
        if feature["kind"] not in KINDS or feature["status"] not in STATUSES:
            raise BoundaryError(f"unknown kind or status in the map: {feature}")
        if (feature["kind"] == "district") != ("city_code" in feature):
            raise BoundaryError(f"a district needs a city_code, nothing else has one: {feature}")
        if key in codes or source(feature) in sources:
            raise BoundaryError(f"mapped twice: {feature}")
        codes.add(key)
        sources.add(source(feature))

    chosen = [f for f in mapping["features"] if with_candidates or f["status"] == "reference"]
    cities = {f["code"] for f in chosen if f["kind"] == "city"}
    for feature in chosen:
        if feature["kind"] == "district" and feature["city_code"] not in cities:
            raise BoundaryError(f"district {label(feature)} without its city")
    return chosen


def source(feature: dict) -> Tuple[str, int]:
    """The OpenStreetMap element of a feature: a relation, or a closed way where a town has no relation."""
    if ("relation" in feature) == ("way" in feature):
        raise BoundaryError(f"a feature needs a relation or a way: {feature}")
    kind = "relation" if "relation" in feature else "way"
    return kind, feature[kind]


def label(feature: dict) -> str:
    return "/".join(filter(None, (feature["kind"], feature.get("city_code"), feature["code"])))


def overpass_query(mapping: dict) -> str:
    """Every element of the map, also those not written yet, so one raw file serves later codes."""
    elements = sorted(source(f) for f in mapping["features"] + mapping["without_code"])
    wanted = "".join(
        f"  {kind}(id:{','.join(str(i) for k, i in elements if k == kind)});\n"
        for kind in ("relation", "way") if any(k == kind for k, _ in elements))
    return f"[out:json][timeout:300];\n(\n{wanted});\nout geom;"


# --- raw data ----------------------------------------------------------------------------------


def member_ways(element: dict, name: str) -> Dict[str, Dict[int, List[Point]]]:
    ways: Dict[str, Dict[int, List[Point]]] = {"outer": {}, "inner": {}}
    members = element.get("members", [])
    if element["type"] == "way":
        members = [{"type": "way", "ref": element["id"], "role": "outer",
                    "geometry": element.get("geometry")}]
    for member in members:
        if member["type"] != "way":
            continue
        role = member["role"] or "outer"
        if role not in ways:
            raise BoundaryError(f"{name}: way {member['ref']} has the unknown role {role!r}")
        geometry = member.get("geometry") or []
        if len(geometry) < 2 or any(node is None for node in geometry):
            raise BoundaryError(f"{name}: way {member['ref']} has no full geometry (`out geom`?)")
        ways[role][member["ref"]] = [(node["lon"], node["lat"]) for node in geometry]
    if not ways["outer"]:
        raise BoundaryError(f"{name}: no outer way")
    return ways


# --- simplification ----------------------------------------------------------------------------


def douglas_peucker(points: List[Point], tolerance: float) -> List[Point]:
    """Douglas-Peucker with the tolerance in metres; the two ends stay."""
    if len(points) < 3 or tolerance <= 0:
        return points
    shrink = math.cos(math.radians(points[0][1]))
    flat = [(x * shrink * METRES_PER_DEGREE, y * METRES_PER_DEGREE) for x, y in points]
    keep = {0, len(points) - 1}
    stack = [(0, len(points) - 1)]
    while stack:
        first, last = stack.pop()
        (ax, ay), (bx, by) = flat[first], flat[last]
        dx, dy = bx - ax, by - ay
        length = dx * dx + dy * dy
        worst, index = 0.0, -1
        for i in range(first + 1, last):
            px, py = flat[i][0] - ax, flat[i][1] - ay
            along = 0.0 if length == 0 else max(0.0, min(1.0, (px * dx + py * dy) / length))
            distance = math.hypot(px - along * dx, py - along * dy)
            if distance > worst:
                worst, index = distance, i
        if worst > tolerance:
            keep.add(index)
            stack += [(first, index), (index, last)]
    return [points[i] for i in sorted(keep)]


def simplify_way(points: List[Point], fixed: Set[Point], tolerance: float) -> List[Point]:
    result = [points[0]]
    start = 0
    for i in range(1, len(points)):
        if i == len(points) - 1 or points[i] in fixed:
            result += douglas_peucker(points[start:i + 1], tolerance)[1:]
            start = i
    return result


def shared_points(ways: Dict[int, List[Point]]) -> Set[Point]:
    """The points that two ways have in common: junctions, and borders drawn twice."""
    seen: Set[Point] = set()
    shared: Set[Point] = set()
    for points in ways.values():
        own = set(points)
        shared |= own & seen
        seen |= own
    return shared


# --- rings -------------------------------------------------------------------------------------


def join_ways(ways: List[List[Point]], name: str) -> List[List[Point]]:
    """Joins ways end to end, in either direction. A loop is cut off as soon as it closes."""
    at_end: Dict[Point, Set[int]] = {}
    for i, way in enumerate(ways):
        at_end.setdefault(way[0], set()).add(i)
        at_end.setdefault(way[-1], set()).add(i)

    left = set(range(len(ways)))
    rings: List[List[Point]] = []
    while left:
        first = min(left)
        left.remove(first)
        path = [ways[first]]
        while path:
            end = path[-1][-1]
            opened = next((i for i, way in enumerate(path) if way[0] == end), None)
            if opened is not None:
                rings.append([p for way in path[opened:] for p in way[:-1]] + [end])
                del path[opened:]
                continue
            following = min(at_end[end] & left, default=None)
            if following is None:
                raise BoundaryError(f"{name}: a ring does not close at lon {end[0]}, lat {end[1]}")
            left.remove(following)
            way = ways[following]
            path.append(way if way[0] == end else way[::-1])
    return rings


def rounded(ring: List[Point]) -> Ring:
    cells: Ring = []
    for lon, lat in ring:
        cell = (round(lon * SCALE), round(lat * SCALE))
        if not cells or cells[-1] != cell:
            cells.append(cell)
    return cells


def signed_area(ring: Ring) -> int:
    """Twice the area in square units, above zero when counter-clockwise."""
    return sum(a[0] * b[1] - b[0] * a[1] for a, b in zip(ring, ring[1:]))


def covers(ring: Ring, x: float, y: float) -> bool:
    inside = False
    for (ax, ay), (bx, by) in zip(ring, ring[1:]):
        if (ay > y) != (by > y) and x < (bx - ax) * (y - ay) / (by - ay) + ax:
            inside = not inside
    return inside


def polygons(outer: List[Ring], inner: List[Ring], name: str) -> List[Polygon]:
    """Outer rings counter-clockwise, each hole clockwise in the smallest outer ring around it."""
    result = [[r if signed_area(r) > 0 else r[::-1]] for r in outer]
    result.sort(key=lambda polygon: -signed_area(polygon[0]))
    for hole in inner:
        # A corner may lie on the outer ring; the middle of a side is decided by the majority.
        middles = [((a[0] + b[0]) / 2, (a[1] + b[1]) / 2) for a, b in zip(hole, hole[1:])]
        for polygon in reversed(result):
            if 2 * sum(covers(polygon[0], x, y) for x, y in middles) > len(middles):
                polygon.append(hole if signed_area(hole) < 0 else hole[::-1])
                break
        else:
            raise BoundaryError(f"{name}: a hole lies in no outer ring")
    return result


# --- checks ------------------------------------------------------------------------------------


def side(a: Cell, b: Cell, c: Cell) -> int:
    value = (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0])
    return (value > 0) - (value < 0)


def on_segment(a: Cell, b: Cell, c: Cell) -> bool:
    return (side(a, b, c) == 0 and min(a[0], b[0]) <= c[0] <= max(a[0], b[0])
            and min(a[1], b[1]) <= c[1] <= max(a[1], b[1]))


def check_rings(shape: List[Polygon], name: str) -> None:
    """Closed rings of at least four positions that neither cross nor touch themselves or others.

    Two rings may share a corner. The coordinates are integers, so the test is exact.
    """
    segments = []
    for number, ring in enumerate(ring for polygon in shape for ring in polygon):
        if len(ring) < 4 or ring[0] != ring[-1] or signed_area(ring) == 0:
            raise BoundaryError(f"{name}: a ring is open or empty")
        last = len(ring) - 2
        segments += [(number, i, last, ring[i], ring[i + 1]) for i in range(last + 1)]

    grid: Dict[Cell, List[int]] = {}
    for index, (_, _, _, a, b) in enumerate(segments):
        for x in range(min(a[0], b[0]) // GRID, max(a[0], b[0]) // GRID + 1):
            for y in range(min(a[1], b[1]) // GRID, max(a[1], b[1]) // GRID + 1):
                grid.setdefault((x, y), []).append(index)

    for members in grid.values():
        for position, first in enumerate(members):
            ring, i, last, a, b = segments[first]
            for second in members[position + 1:]:
                other, j, _, c, d = segments[second]
                if ring == other and (j - i == 1 or (i == 0 and j == last)):
                    # Neighbours share one corner; they may not fold back onto each other.
                    bad = on_segment(a, b, d if j - i == 1 else c)
                    bad = bad or on_segment(c, d, a if j - i == 1 else b)
                else:
                    crossing = (side(a, b, c) * side(a, b, d) < 0
                                and side(c, d, a) * side(c, d, b) < 0)
                    touching = [p for p in (c, d) if on_segment(a, b, p)]
                    touching += [p for p in (a, b) if on_segment(c, d, p)]
                    corner = ring != other and {a, b} & {c, d} and len(set(touching)) == 1
                    bad = crossing or (bool(touching) and not corner)
                if bad:
                    raise BoundaryError(
                        f"{name}: the boundary crosses or touches itself near lon {a[0] / SCALE}, "
                        f"lat {a[1] / SCALE}; try a smaller tolerance")


def bounds(shape: List[Polygon]) -> Tuple[int, int, int, int]:
    xs = [x for polygon in shape for x, _ in polygon[0]]
    ys = [y for polygon in shape for _, y in polygon[0]]
    return min(xs), min(ys), max(xs), max(ys)


def check_nesting(shapes: List[Tuple[dict, List[Polygon]]], slack: int) -> None:
    """Districts lie in the bounding box of their city, cities in that of the country."""
    boxes = {(f["kind"], f["code"]): bounds(s) for f, s in shapes if f["kind"] != "district"}
    country = next((box for (kind, _), box in boxes.items() if kind == "country"), None)
    if country is None:
        raise BoundaryError("no country in the map")
    for feature, shape in shapes:
        parent = country
        if feature["kind"] == "district":
            parent = boxes[("city", feature["city_code"])]
        box = bounds(shape)
        if (box[0] < parent[0] - slack or box[1] < parent[1] - slack
                or box[2] > parent[2] + slack or box[3] > parent[3] + slack):
            raise BoundaryError(f"{label(feature)} reaches outside the box of its parent")


# --- build -------------------------------------------------------------------------------------


def square_km(shape: List[Polygon]) -> float:
    box = bounds(shape)
    shrink = math.cos(math.radians((box[1] + box[3]) / 2 / SCALE))
    twice = sum(signed_area(ring) for polygon in shape for ring in polygon)
    return twice / 2 * shrink * (METRES_PER_DEGREE / SCALE / 1000) ** 2


def build(raw: dict, features: List[dict],
          tolerance: float) -> List[Tuple[dict, List[Polygon]]]:
    elements = {(e.get("type"), e.get("id")): e for e in raw.get("elements", [])}
    missing = ["{} ({} {})".format(label(f), *source(f))
               for f in features if source(f) not in elements]
    if missing:
        raise BoundaryError("not in the raw file: " + ", ".join(missing))

    members = [member_ways(elements[source(f)], label(f)) for f in features]
    ways = {ref: points for roles in members for by_ref in roles.values()
            for ref, points in by_ref.items()}
    fixed = shared_points(ways)
    simple = {ref: simplify_way(points, fixed, tolerance) for ref, points in ways.items()}

    shapes = []
    for feature, roles in zip(features, members):
        name = label(feature)
        rings = {role: [rounded(ring) for ring in join_ways([simple[r] for r in by_ref], name)]
                 for role, by_ref in roles.items()}
        # A ring thinner than the tolerance has collapsed; the feature itself may not.
        kept = {role: [r for r in found if len(r) >= 4 and signed_area(r) != 0]
                for role, found in rings.items()}
        lost = sum(len(rings[role]) - len(kept[role]) for role in rings)
        if lost:
            print(f"note: {name} lost {lost} ring(s) smaller than the tolerance", file=sys.stderr)
        if not kept["outer"]:
            raise BoundaryError(f"{name}: nothing is left of the geometry")
        shape = polygons(kept["outer"], kept["inner"], name)
        check_rings(shape, name)
        shapes.append((feature, shape))
    check_nesting(shapes, math.ceil(tolerance / METRES_PER_DEGREE * SCALE) + 1)
    return shapes


def notice(raw: dict) -> dict:
    """The notice of ODbL 4.2, which stands in both files; their readers ignore it."""
    return {
        "source": "OpenStreetMap, modified by HOMI: scripts/geo/build_boundaries.py",
        "source_date": raw.get("osm3s", {}).get("timestamp_osm_base"),
        "licence": LICENCE,
        "licence_url": LICENCE_URL,
        "attribution": ATTRIBUTION,
        "attribution_url": ATTRIBUTION_URL,
    }


def outlines(raw: dict, features: List[dict]) -> str:
    """The cities and regions, the smallest first, each as its rings, outer ones and holes alike.

    A ring is one flat list lon, lat, lon, lat … in units of 1 / OUTLINE_SCALE degree, without the
    closing point. A point is inside where a ray from it crosses the rings an odd number of times.
    """
    shapes = build(raw, [f for f in features if f["kind"] != "district"], OUTLINE_TOLERANCE)
    cities = sorted((s for s in shapes if s[0]["kind"] == "city"), key=lambda s: square_km(s[1]))
    lines = []
    for feature, shape in cities:
        rings = []
        for ring in (ring for polygon in shape for ring in polygon):
            points = [(round(x * OUTLINE_SCALE / SCALE), round(y * OUTLINE_SCALE / SCALE))
                      for x, y in ring]
            points = [p for p, following in zip(points, points[1:]) if p != following]
            if len(points) >= 3:
                rings.append([value for point in points for value in point])
        if not rings:
            raise BoundaryError(f"{label(feature)}: nothing is left of the outline")
        lines.append("    " + json.dumps({"code": feature["code"], "rings": rings},
                                         separators=(",", ":")))
    opening = json.dumps({**notice(raw), "scale": OUTLINE_SCALE}, ensure_ascii=False, indent=2)[:-2]
    return opening + ',\n  "outlines": [\n' + ",\n".join(lines) + "\n  ]\n}\n"


def geojson(shapes: List[Tuple[dict, List[Polygon]]], raw: dict) -> str:
    """One feature a line."""
    head = {"type": "FeatureCollection", **notice(raw)}
    lines = []
    for feature, shape in shapes:
        properties = {k: feature[k] for k in ("kind", "code", "city_code") if k in feature}
        properties["osm_{}".format(source(feature)[0])] = source(feature)[1]
        coordinates = [[[[x / SCALE, y / SCALE] for x, y in ring] for ring in polygon]
                       for polygon in shape]
        lines.append(json.dumps({
            "type": "Feature",
            "properties": properties,
            "geometry": {"type": "MultiPolygon", "coordinates": coordinates},
        }, ensure_ascii=False, separators=(",", ":")))
    opening = json.dumps(head, ensure_ascii=False, indent=2)[:-2]
    return opening + ',\n  "features": [\n' + ",\n".join(lines) + "\n  ]\n}\n"


def print_summary(shapes: List[Tuple[dict, List[Polygon]]]) -> None:
    for feature, shape in shapes:
        rings = [ring for polygon in shape for ring in polygon]
        print(f"{label(feature):42} {len(shape):3} polygon(s) {len(rings) - len(shape):2} hole(s) "
              f"{sum(map(len, rings)):6} points {square_km(shape):10.1f} km2")
    for city, shape in shapes:
        if city["kind"] != "city":
            continue
        parts = [square_km(s) for f, s in shapes if f.get("city_code") == city["code"]]
        if parts:
            print(f"{city['code']}: {len(parts)} districts cover "
                  f"{100 * sum(parts) / square_km(shape):.1f} % of its area")


def parse_arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=(__doc__ or "").split("\n", 1)[0])
    parser.add_argument("--map", type=Path, default=MAP_FILE, help="the mapping file")
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("query", help="print the Overpass query for the relations of the map")
    run = commands.add_parser("build", help="convert a downloaded raw file")
    run.add_argument("raw", type=Path, help="the Overpass answer (JSON)")
    run.add_argument("output", type=Path, help="the GeoJSON to write")
    run.add_argument("--tolerance", type=float, default=5.0,
                     help="simplification in metres, 0 for none (default %(default)s)")
    run.add_argument("--outlines", type=Path,
                     help="also write the coarse outlines of the cities and regions (JSON)")
    run.add_argument("--with-candidates", action="store_true",
                     help="also write the codes that were not seen in GET /reference")
    return parser.parse_args()


def main() -> int:
    arguments = parse_arguments()
    try:
        mapping = read_json(arguments.map)
        if arguments.command == "query":
            print(overpass_query(mapping))
            return 0
        raw = read_json(arguments.raw)
        features = mapped_features(mapping, arguments.with_candidates)
        shapes = build(raw, features, arguments.tolerance)
        text = geojson(shapes, raw)
        coarse = outlines(raw, features) if arguments.outlines else ""
        arguments.output.write_text(text, encoding="utf-8")
        if arguments.outlines:
            arguments.outlines.write_text(coarse, encoding="utf-8")
    except (BoundaryError, OSError) as error:
        print(f"error: {error}", file=sys.stderr)
        return 1
    print_summary(shapes)
    print(f"{len(shapes)} features, {len(text.encode('utf-8'))} bytes -> {arguments.output}")
    if arguments.outlines:
        print(f"outlines, {len(coarse.encode('utf-8'))} bytes -> {arguments.outlines}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
