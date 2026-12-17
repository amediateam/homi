// Draws the landing's static map of Tashkent from OpenStreetMap data (ODbL; the page shows the credit).
// See "The map image" in ../README.md for the queries and the command.
import { readFileSync, writeFileSync } from "node:fs";

const [output, ...inputs] = process.argv.slice(2);
if (!output || inputs.length === 0) {
  console.error("usage: node scripts/render-map.mjs <out.svg> <overpass.json>...");
  process.exit(1);
}

// The pins of `GET /landing/pins` are percentages of this extent, so the bounds cannot change on their own.
const bounds = { west: 69.08, south: 41.22, east: 69.42, north: 41.38 };
const width = 1800;
const height = 1125;

const mercator = (lat) => Math.log(Math.tan(Math.PI / 4 + (lat * Math.PI) / 360));
const top = mercator(bounds.north);
const bottom = mercator(bounds.south);
const project = ({ lon, lat }) => [
  ((lon - bounds.west) / (bounds.east - bounds.west)) * width,
  ((top - mercator(lat)) / (top - bottom)) * height,
];

/** One path per way; a point closer than 0.8 px to the previous one adds nothing at this size. */
function path(geometry, closed) {
  const points = geometry.filter(Boolean).map(project);
  if (!points.some(([x, y]) => x >= -20 && x <= width + 20 && y >= -20 && y <= height + 20)) return "";
  const kept = points.filter((point, index) => {
    if (index === 0 || index === points.length - 1) return true;
    const [x, y] = points[index - 1];
    return Math.hypot(point[0] - x, point[1] - y) >= 0.8;
  });
  return "M" + kept.map(([x, y]) => `${x.toFixed(1)} ${y.toFixed(1)}`).join("L") + (closed ? "Z" : "");
}

/** A relation's rings come in pieces; join the pieces that share an end. Islands stay separate rings. */
function joinRings(members) {
  const pieces = members.filter(({ geometry }) => geometry?.length > 1).map(({ geometry }) => [...geometry]);
  const same = (a, b) => a.lat === b.lat && a.lon === b.lon;
  const rings = [];
  while (pieces.length > 0) {
    const ring = pieces.pop();
    while (!same(ring[0], ring.at(-1))) {
      const end = ring.at(-1);
      const next = pieces.findIndex((piece) => same(piece[0], end) || same(piece.at(-1), end));
      if (next === -1) break;
      const [piece] = pieces.splice(next, 1);
      ring.push(...(same(piece[0], end) ? piece : piece.reverse()).slice(1));
    }
    rings.push(ring);
  }
  return rings;
}

const roadWidth = { motorway: 5.2, trunk: 4.8, primary: 4.4, secondary: 3.4, tertiary: 2 };
const layers = { park: "", water: [], river: "", canal: "", rail: "", road: {} };

for (const input of inputs) {
  for (const { type, tags = {}, geometry = [], members = [] } of JSON.parse(readFileSync(input, "utf8")).elements) {
    const rings = type === "relation" ? joinRings(members) : [geometry];
    if (tags.tunnel === "yes") continue;
    const closed = rings.map((ring) => path(ring, true)).join("");
    const open = rings.map((ring) => path(ring, false)).join("");
    if (tags.leisure === "park") layers.park += closed;
    else if (tags.natural === "water") layers.water.push(closed);
    else if (tags.waterway === "river") layers.river += open;
    else if (tags.waterway === "canal") layers.canal += open;
    else if (tags.railway === "rail" && !tags.service) layers.rail += open;
    else if (tags.highway) {
      const kind = tags.highway.replace("_link", "");
      if (roadWidth[kind]) layers.road[kind] = (layers.road[kind] ?? "") + open;
    }
  }
}

const roads = Object.keys(roadWidth).reverse().filter((kind) => layers.road[kind]);
const stroke = (d, color, size, extra = "") => `<path d="${d}" stroke="${color}" stroke-width="${size}"${extra}/>`;

writeFileSync(output, `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" width="${width}" height="${height}">
<rect width="${width}" height="${height}" fill="#eeeff1"/>
<path d="${layers.park}" fill="#dde8d8"/>
${layers.water.map((d) => `<path d="${d}" fill="#cfdfe9" fill-rule="evenodd"/>`).join("\n")}
<g fill="none" stroke-linecap="round" stroke-linejoin="round">
${stroke(layers.canal, "#cfdfe9", 1.6)}
${stroke(layers.river, "#cfdfe9", 3)}
${stroke(layers.rail, "#cdcdd2", 1.2, ' stroke-dasharray="5 4" stroke-linecap="butt"')}
${roads.map((kind) => stroke(layers.road[kind], "#d9dadf", roadWidth[kind] + 1.4)).join("\n")}
${roads.map((kind) => stroke(layers.road[kind], "#ffffff", roadWidth[kind])).join("\n")}
</g>
</svg>
`);
