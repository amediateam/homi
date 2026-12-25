import { readFileSync } from "node:fs";
import { join } from "node:path";

import { afterEach, describe, expect, it, vi } from "vitest";

import { loadOutlines, locateRegion, OUTLINES_TIMEOUT_MS, regionAt, type RegionOutlines } from "@/features/city/regionAt";

/** HOMI's own reference data, whose codes the outlines carry (WP-97). */
const REFERENCE = join(import.meta.dirname, "../../../../backend/resources/reference/reference.json");

afterEach(() => {
  vi.doUnmock("@/features/city/regionOutlines.json");
  vi.resetModules();
  vi.useRealTimers();
});

describe("the outlines of the cities and regions (WP-98)", () => {
  it("name every city and region of HOMI's reference data and no other", async () => {
    const reference = JSON.parse(readFileSync(REFERENCE, "utf8")) as { cities: { code: string }[] };
    const { outlines } = (await loadOutlines())!;

    expect(outlines.map(({ code }) => code).sort()).toEqual(reference.cities.map(({ code }) => code).sort());
  });

  it.each([
    // Towns the nearest regional centre gets wrong (KI-96).
    ["Bekabad", 40.2208, 69.2697, "tashkent_region"],
    ["Chinaz", 40.936, 68.762, "tashkent_region"],
    ["Shahrisabz", 39.052, 66.83, "kashkadarya_region"],
    ["Zarafshan", 41.58, 64.2, "navoi_region"],
    ["Denau", 38.267, 67.9, "surkhandarya_region"],
    ["Kungrad", 43.05, 58.85, "karakalpakstan"],
    ["Beruni, across the river from Khorezm", 41.69, 60.75, "karakalpakstan"],
    // An enclave of the Fergana region in Kyrgyzstan.
    ["Sokh", 39.96, 71.13, "fergana_region"],
    // A city of its own before the region around it.
    ["Andijan", 40.7821, 72.3442, "andijan"],
    ["Asaka", 40.6415, 72.2387, "andijan_region"],
    ["Yangi Toshkent", 41.24, 69.42, "tashkent"],
    ["Osh, abroad", 40.51, 72.8, null],
    ["Moscow", 55.7558, 37.6173, null],
  ])("%s", async (_, lat, lon, code) => {
    expect(await locateRegion({ lat, lon })).toEqual({ code });
  });
});

describe("regionAt", () => {
  const square = (from: number, to: number) => [from, from, to, from, to, to, from, to];
  const data: RegionOutlines = {
    scale: 10,
    outlines: [
      { code: "town", rings: [square(40, 50)] },
      { code: "region", rings: [square(0, 100), square(60, 80)] },
    ],
  };

  it("takes the first outline around the point and leaves a hole out", () => {
    expect(regionAt({ lat: 4.5, lon: 4.5 }, data)).toBe("town");
    expect(regionAt({ lat: 1, lon: 1 }, data)).toBe("region");
    expect(regionAt({ lat: 7, lon: 7 }, data)).toBeNull();
    expect(regionAt({ lat: 11, lon: 5 }, data)).toBeNull();
  });
});

describe("locateRegion without outlines", () => {
  it("answers null when they fail to load, and the next call tries again", async () => {
    vi.resetModules();
    vi.doMock("@/features/city/regionOutlines.json", () => {
      throw new Error("chunk");
    });
    const fresh = await import("@/features/city/regionAt");
    expect(await fresh.locateRegion({ lat: 41.24, lon: 69.42 })).toBeNull();

    vi.doUnmock("@/features/city/regionOutlines.json");
    expect(await fresh.loadOutlines()).not.toBeNull();
  });

  it("does not wait for them longer than its limit", async () => {
    vi.resetModules();
    vi.doMock("@/features/city/regionOutlines.json", () => new Promise(() => undefined));
    const fresh = await import("@/features/city/regionAt");
    vi.useFakeTimers();
    const answer = fresh.locateRegion({ lat: 41.24, lon: 69.42 });
    await vi.advanceTimersByTimeAsync(OUTLINES_TIMEOUT_MS);

    expect(await answer).toBeNull();
  });
});
