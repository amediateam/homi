import type { GeoPoint } from "./nearestCity";

/** The longest wait for the outlines after the position is known. */
export const OUTLINES_TIMEOUT_MS = 3000;

interface Outline {
  readonly code: string;
  /** Outer rings and holes alike: flat lists `lon, lat, lon, lat …` in units of 1 / `scale` degree, not closed. */
  readonly rings: readonly (readonly number[])[];
}

export interface RegionOutlines {
  readonly scale: number;
  /** The smallest first: the city of Andijan before its region. */
  readonly outlines: readonly Outline[];
}

let loaded: Promise<RegionOutlines | null> | null = null;

/**
 * The outlines of HOMI's cities and regions, about 15 kB, loaded once and only when the location row is tapped;
 * `null` when they cannot be loaded, and the next call tries again. Generated from OpenStreetMap, never edited by hand:
 * `scripts/geo/build_boundaries.py` (`docs/infrastructure/geo-boundaries.md`).
 */
export function loadOutlines(): Promise<RegionOutlines | null> {
  loaded ??= import("./regionOutlines.json").then(
    (module): RegionOutlines => module.default,
    () => {
      loaded = null;
      return null;
    },
  );
  return loaded;
}

/** The code of the smallest outline around the point, or `null` outside all of them. Even-odd rule over every ring. */
export function regionAt(point: GeoPoint, { scale, outlines }: RegionOutlines): string | null {
  const x = point.lon * scale;
  const y = point.lat * scale;
  const covers = ({ rings }: Outline) => {
    let inside = false;
    for (const ring of rings) {
      let ax = ring[ring.length - 2]!;
      let ay = ring[ring.length - 1]!;
      for (let i = 0; i < ring.length; i += 2) {
        const bx = ring[i]!;
        const by = ring[i + 1]!;
        if (ay > y !== by > y && x < ((bx - ax) * (y - ay)) / (by - ay) + ax) {
          inside = !inside;
        }
        ax = bx;
        ay = by;
      }
    }
    return inside;
  };
  return outlines.find(covers)?.code ?? null;
}

/**
 * The city or region whose outline holds the position, `code: null` outside all of them; `null` when the outlines did
 * not load in time, so nothing is known. The position stays on the device.
 */
export async function locateRegion(point: GeoPoint): Promise<{ code: string | null } | null> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  const late = new Promise<null>((resolve) => {
    timer = setTimeout(() => resolve(null), OUTLINES_TIMEOUT_MS);
  });
  const outlines = await Promise.race([loadOutlines(), late]);
  clearTimeout(timer);
  return outlines === null ? null : { code: regionAt(point, outlines) };
}
