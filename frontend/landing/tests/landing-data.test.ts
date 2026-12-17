import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { SourceDriver } from "@homi/types";

import { getLive, getOwnerEnabled, getPins } from "../lib/landing-data";
import { listingUrl } from "../lib/links/telegram";
import { live, pins } from "./fixtures/landing-data";

const origin = "https://api.example.test/api/v1";
const unavailable = () => Response.json(
  { success: false, code: "source_unavailable", message: "Unavailable" },
  { status: 503 },
);
const answer = (data: unknown, source: SourceDriver = "legacy") => Response.json({
  success: true,
  data,
  meta: { source },
});

function mockFetch(response: Response) {
  const fetch = vi.fn<typeof globalThis.fetch>().mockResolvedValue(response);
  vi.stubGlobal("fetch", fetch);
  return fetch;
}

beforeEach(() => {
  vi.stubEnv("API_URL", origin + "/");
  vi.stubEnv("NEXT_PUBLIC_API_URL", "https://public.example.test/api/v1");
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

describe("landing data", () => {
  it("loads live data in the page locale and normalizes district counts and latest cards", async () => {
    const fetch = mockFetch(answer(live, "stub"));
    const result = await getLive("uz");

    expect(fetch).toHaveBeenCalledWith(new URL(`${origin}/landing/live`), expect.objectContaining({
      headers: { Accept: "application/json", "Accept-Language": "uz" },
      method: "GET",
    }));
    expect(result).toEqual({
      source: "stub",
      data: {
        ...live,
        latest: [{
          number: 125001,
          rooms: 3,
          price_usd: 750,
          delta_pct: -12,
          tone: "good",
          district: { code: "chilonzor", name: "Chilanzar" },
          area: 63,
          seen_at: "2026-12-15T08:40:00Z",
        }],
        showcase: {
          rent: [{ district_code: "chilonzor", count: 42 }],
          sale: live.showcase.sale,
        },
      },
    });
  });

  it("loads sale pins with the public API URL fallback and accepts both null floor fields", async () => {
    vi.stubEnv("API_URL", undefined);
    const fetch = mockFetch(answer({ ...pins, medians: [], bargains_week: null }));
    const result = await getPins("en", "sale");

    expect(fetch).toHaveBeenCalledWith(
      new URL("https://public.example.test/api/v1/landing/pins?deal=sale"),
      expect.objectContaining({ headers: { Accept: "application/json", "Accept-Language": "en" } }),
    );
    expect(result?.data.pins).toMatchObject([
      {
        district: { code: "chilonzor", name: "Chilanzar" },
        floor: null,
        floors_total: null,
        photo_url: pins.pins[0].photo_url,
      },
      { district: { code: null, name: "District from the API" } },
    ]);
  });

  it("keeps a valid leap day, fractional seconds and an explicit numeric offset", async () => {
    const now = "2024-02-29T01:15:00.123+05:00";
    mockFetch(answer({ ...live, now }, "legacy"));
    await expect(getLive("ru")).resolves.toMatchObject({ source: "legacy", data: { now, day: live.day } });
  });

  it("keeps pins with a missing listing link or a link for a different bot", async () => {
    mockFetch(answer({
      ...pins,
      pins: [
        { ...pins.pins[0], link: undefined },
        { ...pins.pins[1], link: "https://t.me/other_bot?startapp=l_99-web" },
      ],
    }));
    const result = await getPins("en", "sale");

    expect(result?.data.pins.map((pin) => listingUrl("homi_bot", pin.number))).toEqual([
      "https://t.me/homi_bot?startapp=l_125001-web",
      "https://t.me/homi_bot?startapp=l_125002-web",
    ]);
    expect(result?.data.pins[1]).not.toHaveProperty("link");
  });

  it("sums the alias and canonical district counts for each deal", async () => {
    const existingSale = live.showcase.sale[0];
    mockFetch(answer({
      ...live,
      showcase: {
        rent: [...live.showcase.rent, { district_code: "chilonzor", count: 7 }],
        sale: [existingSale, { district_code: "chilonzor", count: 11 }, { district_code: "chilanzar", count: 5 }],
      },
    }));

    expect((await getLive("ru"))?.data.showcase).toEqual({
      rent: [{ district_code: "chilonzor", count: 49 }],
      sale: [existingSale, { district_code: "chilonzor", count: 16 }],
    });
  });

  it("keeps only canonical district codes in savings rows, dropping point medians", async () => {
    const fetch = mockFetch(answer(pins));
    const result = await getPins("ru", "rent");
    expect(fetch).toHaveBeenCalledWith(new URL(`${origin}/landing/pins?deal=rent`), expect.anything());
    expect(result?.data.medians).toEqual([{ district_code: "chilonzor", rooms: 3, median_usd: 800, n: 16 }]);
  });

  it("keeps the median with the largest sample per canonical district and room count", async () => {
    const canonical = { district_code: "chilonzor", rooms: 2, median_usd: 740, n: 14 };
    const anotherDistrict = { district_code: "yunusobod", rooms: 3, median_usd: 820, n: 19 };
    mockFetch(answer({
      ...pins,
      medians: [
        ...pins.medians,
        { district_code: "chilonzor", rooms: 3, median_usd: 780, n: 10 },
        { district_code: "chilanzar", rooms: 2, median_usd: 730, n: 12 },
        canonical,
        anotherDistrict,
      ],
    }));

    expect((await getPins("ru", "rent"))?.data.medians).toEqual([
      { district_code: "chilonzor", rooms: 3, median_usd: 800, n: 16 },
      canonical,
      anotherDistrict,
    ]);
  });

  it.each([["x", -1], ["x", 101], ["y", -1], ["y", 101]] as const)(
    "rejects pins with a %s coordinate of %s",
    async (coordinate, value) => {
      mockFetch(answer({ ...pins, pins: [{ ...pins.pins[0], [coordinate]: value }] }));
      await expect(getPins("ru", "rent")).resolves.toBeNull();
    },
  );

  it.each([["suspicious", null], ["a new label", null], ["no_repair", "no_repair"], [null, null]])(
    "lets the tone %j out as %j",
    async (tone, shown) => {
      mockFetch(answer({ ...pins, pins: [{ ...pins.pins[0], tone }] }));
      expect((await getPins("ru", "rent"))?.data.pins[0].tone).toBe(shown);
      mockFetch(answer({ ...live, latest: [{ ...live.latest[0], tone }] }));
      expect((await getLive("ru"))?.data.latest[0].tone).toBe(shown);
    },
  );

  it("gives a pin's place to one decimal", async () => {
    mockFetch(answer({ ...pins, pins: [{ ...pins.pins[0], x: 41.23456, y: 99.96 }] }));
    expect((await getPins("ru", "rent"))?.data.pins[0]).toMatchObject({ x: 41.2, y: 100 });
  });

  it("accepts pins at the map edges", async () => {
    mockFetch(answer({ ...pins, pins: [{ ...pins.pins[0], x: 0, y: 100 }] }));
    await expect(getPins("ru", "rent")).resolves.toMatchObject({ data: { pins: [{ x: 0, y: 100 }] } });
  });

  const offsetless = "2026-12-15T08:45:00";
  it.each([
    ["now", { ...live, now: offsetless }],
    ["generated_at", { ...live, generated_at: offsetless }],
    ["seen_at", { ...live, latest: [{ ...live.latest[0], seen_at: offsetless }] }],
  ] as const)("rejects live data with offsetless %s", async (_field, data) => {
    mockFetch(answer(data));
    await expect(getLive("en")).resolves.toBeNull();
  });

  it("rejects an offsetless pins timestamp", async () => {
    mockFetch(answer({ ...pins, generated_at: offsetless }));
    await expect(getPins("en", "rent")).resolves.toBeNull();
  });

  const impossibleDate = "2026-02-30T08:45:00Z";
  it.each([
    ["now", { ...live, now: impossibleDate }],
    ["generated_at", { ...live, generated_at: impossibleDate }],
    ["seen_at", { ...live, latest: [{ ...live.latest[0], seen_at: impossibleDate }] }],
  ] as const)("rejects an impossible calendar date in live %s", async (_field, data) => {
    mockFetch(answer(data));
    await expect(getLive("en")).resolves.toBeNull();
  });

  it("rejects an impossible calendar date with a numeric offset in pins", async () => {
    mockFetch(answer({ ...pins, generated_at: "2026-02-29T08:45:00+05:00" }));
    await expect(getPins("en", "rent")).resolves.toBeNull();
  });

  it.each([-1, 1.5, Number.MAX_SAFE_INTEGER + 1])("rejects invalid live and pins counts of %s", async (count) => {
    const liveCases = {
      day: { ...live, day: count },
      week: { ...live, week: count },
      all: { ...live, sheet: { ...live.sheet, all: { ...live.sheet.all, count } } },
      demo: { ...live, sheet: { ...live.sheet, demo: { ...live.sheet.demo, count } } },
      rent: { ...live, showcase: { ...live.showcase, rent: [{ district_code: "chilonzor", count }] } },
      sale: { ...live, showcase: { ...live.showcase, sale: [{ district_code: "chilonzor", count }] } },
    };
    for (const [field, data] of Object.entries(liveCases)) {
      mockFetch(answer(data));
      await expect(getLive("en"), field).resolves.toBeNull();
    }

    const pinCases = {
      bargains_week: { ...pins, bargains_week: count },
      n: { ...pins, medians: [{ ...pins.medians[0], n: count }] },
    };
    for (const [field, data] of Object.entries(pinCases)) {
      mockFetch(answer(data));
      await expect(getPins("en", "rent"), field).resolves.toBeNull();
    }
  });

  it("rejects an unsafe total when valid showcase counts are merged", async () => {
    mockFetch(answer({
      ...live,
      showcase: {
        ...live.showcase,
        rent: [{ district_code: "chilanzar", count: Number.MAX_SAFE_INTEGER }, { district_code: "chilonzor", count: 1 }],
      },
    }));
    await expect(getLive("en")).resolves.toBeNull();
  });

  it("keeps safe count boundaries, decimal prices and medians, and fractional daily averages", async () => {
    const latest = { ...live.latest[0], price_usd: 750.25 };
    mockFetch(answer({ ...live, day: 0, week: Number.MAX_SAFE_INTEGER, latest: [latest] }));
    await expect(getLive("en")).resolves.toMatchObject({
      data: { day: 0, week: Number.MAX_SAFE_INTEGER, latest: [{ price_usd: 750.25 }], sheet: { demo: { per_day: 11.5 } } },
    });

    const median = { ...pins.medians[0], median_usd: 800.5, n: 0 };
    const pin = { ...pins.pins[0], price_usd: 750.25 };
    mockFetch(answer({ ...pins, bargains_week: 0, pins: [pin], medians: [median] }));
    await expect(getPins("en", "rent")).resolves.toMatchObject({
      data: { bargains_week: 0, pins: [{ price_usd: 750.25 }], medians: [{ median_usd: 800.5, n: 0 }] },
    });
  });

  it.each(["http://media.example.test/photo.webp", "/photo.webp", "https:photo.webp", 42])(
    "replaces an invalid photo URL (%s) with null",
    async (photo_url) => {
      mockFetch(answer({ ...pins, pins: [{ ...pins.pins[0], photo_url }] }));
      await expect(getPins("en", "rent")).resolves.toMatchObject({
        data: { pins: [{ number: pins.pins[0].number, photo_url: null }] },
      });
    },
  );

  it("returns null for an unavailable live or pins source", async () => {
    const fetch = mockFetch(unavailable());
    fetch.mockResolvedValueOnce(unavailable());
    expect(await getLive("ru")).toBeNull();
    expect(await getPins("ru", "rent")).toBeNull();
  });

  it("returns null for malformed live, pins and source shapes", async () => {
    const fetch = mockFetch(answer(undefined));
    fetch
      .mockResolvedValueOnce(answer({ ...live, sheet: { ...live.sheet, all: { count: "4100" } } }))
      .mockResolvedValueOnce(answer({ ...pins, pins: [{ ...pins.pins[0], floors_total: "8" }] }))
      .mockResolvedValueOnce(Response.json({ success: true, data: live, meta: { source: "unknown" } }))
      .mockResolvedValueOnce(Response.json({ success: false, data: live, meta: { source: "stub" } }));
    expect(await getLive("en")).toBeNull();
    expect(await getPins("en", "rent")).toBeNull();
    expect(await getLive("en")).toBeNull();
    expect(await getLive("en")).toBeNull();
  });

  const reads = [
    ["live", () => getLive("ru"), null],
    ["pins", () => getPins("ru", "rent"), null],
    ["reference", () => getOwnerEnabled("ru"), false],
  ] as const;

  it.each(reads)("rejects redirects from %s", async (_name, read, fallback) => {
    const fetch = mockFetch(Response.redirect("https://redirect.example.test/"));
    await expect(read()).resolves.toBe(fallback);
    expect(fetch).toHaveBeenCalledWith(expect.any(URL), expect.objectContaining({ redirect: "error" }));
  });

  it.each(reads)("aborts %s at three seconds and returns the fallback", async (_name, read, fallback) => {
    vi.useFakeTimers();
    let signal: AbortSignal | null | undefined;
    vi.stubGlobal("fetch", vi.fn<typeof globalThis.fetch>().mockImplementation((_url, init) => {
      signal = init?.signal;
      return new Promise((_resolve, reject) => {
        signal?.addEventListener("abort", () => reject(signal?.reason), { once: true });
      });
    }));

    const result = read();
    await vi.advanceTimersByTimeAsync(2999);
    expect(signal?.aborted).toBe(false);
    await vi.advanceTimersByTimeAsync(1);
    expect(signal?.aborted).toBe(true);
    await expect(result).resolves.toBe(fallback);
  });
});

describe("landing owner switch", () => {
  it.each([true, false])("reads a boolean %s from the public reference in the page locale", async (ownerEnabled) => {
    const fetch = mockFetch(answer({ owner_enabled: ownerEnabled }));
    expect(await getOwnerEnabled("uz")).toBe(ownerEnabled);
    expect(fetch).toHaveBeenCalledWith(new URL(`${origin}/reference`), expect.objectContaining({
      headers: { Accept: "application/json", "Accept-Language": "uz" },
    }));
  });

  it("fails closed for a reference error", async () => {
    mockFetch(unavailable());
    expect(await getOwnerEnabled("ru")).toBe(false);
  });

  it("fails closed for a string owner switch", async () => {
    mockFetch(answer({ owner_enabled: "true" }));
    expect(await getOwnerEnabled("ru")).toBe(false);
  });

  it.each([undefined, { source: "unknown" }])("fails closed with invalid or missing source metadata (%j)", async (meta) => {
    mockFetch(Response.json({ success: true, data: { owner_enabled: true }, meta }));
    expect(await getOwnerEnabled("ru")).toBe(false);
  });
});
