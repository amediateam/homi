// JavaScript per route of the Mini App and the landing (WP-70, "Performance budgets"): what a browser downloads to open
// each route, from the output of `next build`, compared with the committed scripts/perf/bundle-baseline.json.
//
//   node scripts/perf/bundle-size.mjs [app landing]                    # compare: exit 1 when a route grew above 10 %
//   node scripts/perf/bundle-size.mjs --report [app landing]           # print the sizes only; no baseline needed
//   node scripts/perf/bundle-size.mjs --write-baseline [app landing]   # write the measured sizes as the baseline
//
// Build first, the way .github/workflows/frontend.yml does, because the values of NEXT_PUBLIC_* names are part of the
// JavaScript. Write the baseline in the PR that accepts a growth, and say why there.
//
// `next build` has printed no sizes since Next.js 16. A route's files are read from the manifests the server itself
// uses: `rootMainFiles` of the page's build-manifest.json and `entryJSFiles` of its client reference manifest (the page,
// its layouts and boundaries; intercepted and parallel pages of one address are one route). The size is the sum of the
// files compressed with gzip. Chunks a page loads later (`import()`: the map, PostHog) are not in it: the budget of the
// running app, frontend/app/perf-budgets.json (WP-33), covers those.
//
// Exit 0 within the limit, 1 a route above it, 2 a wrong call, no build or no baseline.
import { existsSync, readFileSync, writeFileSync } from "node:fs";
import { join, relative } from "node:path";
import { runInNewContext } from "node:vm";
import { gzipSync } from "node:zlib";

const ROOT = join(import.meta.dirname, "..", "..");
const BASELINE = join(import.meta.dirname, "bundle-baseline.json");
const APPS = ["app", "landing"];
const LIMIT_PERCENT = 10;

const show = (path) => relative(ROOT, path);

function stop(message) {
  console.error(`bundle-size: ${message}`);
  process.exit(2);
}

const readJson = (path) => {
  if (!existsSync(path)) {
    stop(`${show(path)} is missing`);
  }
  return JSON.parse(readFileSync(path, "utf8"));
};

/** The files of `entryJSFiles`, from the script that assigns a page's client reference manifest. */
function entryFiles(path) {
  if (!existsSync(path)) {
    stop(`${show(path)} is missing: does this Next.js version write another manifest?`);
  }
  const context = {};
  runInNewContext(readFileSync(path, "utf8"), context);
  const manifests = Object.values(context.__RSC_MANIFEST ?? {});
  if (manifests.length === 0 || manifests.some((manifest) => !manifest.entryJSFiles)) {
    stop(`${show(path)} has no entryJSFiles: does this Next.js version write another manifest?`);
  }
  return manifests.flatMap((manifest) => Object.values(manifest.entryJSFiles).flat());
}

/** `{ route: Set<file under .next> }` of a build. */
function filesByRoute(next) {
  const routes = {};
  for (const [page, route] of Object.entries(readJson(join(next, "app-path-routes-manifest.json")))) {
    if (!page.endsWith("/page")) {
      continue;
    }
    const files = (routes[route] ??= new Set());
    const { rootMainFiles } = readJson(join(next, "server", "app", page, "build-manifest.json"));
    for (const file of [...rootMainFiles, ...entryFiles(join(next, "server", "app", `${page}_client-reference-manifest.js`))]) {
      files.add(file);
    }
  }
  return routes;
}

/** Next.js's own list of the same files, where the version writes it: a route it sees otherwise is worth a look. */
function crossCheck(next, routes) {
  const path = join(next, "diagnostics", "route-bundle-stats.json");
  if (!existsSync(path)) {
    return;
  }
  const differs = readJson(path).filter(({ route, firstLoadChunkPaths }) => {
    const files = firstLoadChunkPaths.map((file) => file.replace(/^\.next\//, ""));
    return routes[route]?.size !== files.length || files.some((file) => !routes[route].has(file));
  });
  if (differs.length > 0) {
    console.log(`NOTE  ${show(path)} lists other files for ${differs.length} route(s), for example ${differs[0].route}`);
  }
}

/** `{ route: bytes }` of the production build of `app`. */
function measure(app) {
  const next = join(ROOT, "frontend", app, ".next");
  if (!existsSync(join(next, "BUILD_ID"))) {
    stop(`no production build in ${show(next)}: run pnpm --filter ${app} build in frontend/ first`);
  }
  const compressed = new Map();
  const size = (file) => {
    if (!compressed.has(file)) {
      compressed.set(file, gzipSync(readFileSync(join(next, file))).length);
    }
    return compressed.get(file);
  };
  const routes = filesByRoute(next);
  crossCheck(next, routes);
  return Object.fromEntries(
    Object.entries(routes)
      .map(([route, files]) => [route, [...files].reduce((sum, file) => sum + size(file), 0)])
      .sort(([a], [b]) => (a < b ? -1 : 1)),
  );
}

const args = process.argv.slice(2);
const flags = args.filter((arg) => arg.startsWith("--"));
const named = args.filter((arg) => !arg.startsWith("--"));
if (flags.length > 1 || flags.some((flag) => !["--report", "--write-baseline"].includes(flag)) || named.some((app) => !APPS.includes(app))) {
  stop("usage: node scripts/perf/bundle-size.mjs [--report | --write-baseline] [app] [landing]");
}
const [flag] = flags;
const apps = named.length > 0 ? named : APPS;
if (flag === undefined && !existsSync(BASELINE)) {
  stop(`no baseline: write ${show(BASELINE)} with --write-baseline after a build, or print the sizes with --report`);
}
const baseline = existsSync(BASELINE) ? readJson(BASELINE) : { apps: {} };

const measured = Object.fromEntries(apps.map((app) => [app, measure(app)]));
const tooLarge = [];
for (const app of apps) {
  const before = baseline.apps[app] ?? {};
  console.log(`${app}: JavaScript per route, gzip bytes`);
  for (const [route, bytes] of Object.entries(measured[app])) {
    const growth = before[route] ? (bytes / before[route] - 1) * 100 : null;
    const over = growth !== null && growth > LIMIT_PERCENT;
    if (over) {
      tooLarge.push(`${app} ${route}: ${before[route]} → ${bytes} (+${growth.toFixed(1)} %)`);
    }
    const change = growth === null ? "not in the baseline" : `${growth >= 0 ? "+" : ""}${growth.toFixed(1)} %`;
    console.log(`  ${String(bytes).padStart(9)}  ${change.padStart(20)}  ${route}${over ? "  <-- above the limit" : ""}`);
  }
  for (const route of Object.keys(before).filter((name) => !(name in measured[app]))) {
    console.log(`  ${"-".padStart(9)}  ${"gone".padStart(20)}  ${route}`);
  }
}

if (flag === "--write-baseline") {
  const next = readJson(join(ROOT, "frontend", "app", "package.json")).dependencies.next;
  const content = {
    about: "JavaScript per route (gzip bytes), written by scripts/perf/bundle-size.mjs --write-baseline. Do not edit by hand.",
    date: new Date().toISOString().slice(0, 10),
    next,
    apps: { ...baseline.apps, ...measured },
  };
  writeFileSync(BASELINE, `${JSON.stringify(content, null, 2)}\n`);
  console.log(`bundle-size: wrote ${show(BASELINE)}`);
} else if (flag === "--report") {
  console.log("bundle-size: report only, nothing was judged");
} else if (tooLarge.length > 0) {
  console.error(`bundle-size: ${tooLarge.length} route(s) grew above ${LIMIT_PERCENT} %\n${tooLarge.map((line) => `  ${line}`).join("\n")}`);
  process.exit(1);
} else {
  console.log(`bundle-size: every route is within ${LIMIT_PERCENT} % of the baseline of ${baseline.date}`);
}
