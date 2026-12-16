import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { SourceDriver } from "@homi/types";

import { getLive, getOwnerEnabled, getPins } from "../lib/landing-data";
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
        latest: [{ ...live.latest[0], district: { code: "chilonzor", name: "Chilanzar" } }],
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
    expect(result?.source).toBe("legacy");
    expect(result?.data.pins).toMatchObject([
      { district: { code: "chilonzor", name: "Chilanzar" }, floor: null, floors_total: null },
      { district: { code: null, name: "District from the API" } },
    ]);
  });

  it("keeps only canonical district codes in savings rows, dropping point medians", async () => {
    const fetch = mockFetch(answer(pins));
    const result = await getPins("ru", "rent");
    expect(fetch).toHaveBeenCalledWith(new URL(`${origin}/landing/pins?deal=rent`), expect.anything());
    expect(result?.data.medians).toEqual([{ district_code: "chilonzor", rooms: 3, median_usd: 800, n: 16 }]);
  });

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
      .mockResolvedValueOnce(Response.json({ success: true, data: live, meta: { source: "unknown" } }));
    expect(await getLive("en")).toBeNull();
    expect(await getPins("en", "rent")).toBeNull();
    expect(await getLive("en")).toBeNull();
  });

  it("aborts at three seconds and returns null", async () => {
    vi.useFakeTimers();
    let signal: AbortSignal | null | undefined;
    vi.stubGlobal("fetch", vi.fn<typeof globalThis.fetch>().mockImplementation((_url, init) => {
      signal = init?.signal;
      return new Promise((_resolve, reject) => {
        signal?.addEventListener("abort", () => reject(signal?.reason), { once: true });
      });
    }));

    const result = getLive("ru");
    await vi.advanceTimersByTimeAsync(2999);
    expect(signal?.aborted).toBe(false);
    await vi.advanceTimersByTimeAsync(1);
    expect(signal?.aborted).toBe(true);
    await expect(result).resolves.toBeNull();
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

  it("fails closed for reference errors and a non-boolean owner switch", async () => {
    const fetch = mockFetch(unavailable());
    fetch.mockResolvedValueOnce(answer({ owner_enabled: "true" }));
    expect(await getOwnerEnabled("ru")).toBe(false);
    expect(await getOwnerEnabled("ru")).toBe(false);
  });
});
