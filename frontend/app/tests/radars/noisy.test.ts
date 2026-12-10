import { describe, expect, it, vi } from "vitest";

const state = vi.hoisted(() => ({
  calls: [] as { path: string; query: string; signal: AbortSignal | undefined }[],
  answer: (): Promise<unknown> => Promise.resolve({ ok: true, data: { week: 140, days: 7, options: [] } }),
}));
vi.mock("@/lib/api/browser", () => ({
  bffFetch: (path: string, options: { query: URLSearchParams; signal?: AbortSignal }) => {
    state.calls.push({ path, query: options.query.toString(), signal: options.signal });
    return state.answer();
  },
}));

import { defaultFilters, DEFAULT_RULES, toApiQuery } from "@homi/search";

import { readFlow } from "@/features/filters/readFlow";
import { isNoisyFlow, NOISY_RADAR_PER_DAY } from "@/features/radars/noisy";

const flow = (week: number, days: number) => ({ week, days, options: [] });

describe("isNoisyFlow (BR-APP-129, DEC-130)", () => {
  it("is legacy's 15 a day", () => {
    expect(NOISY_RADAR_PER_DAY).toBe(15);
  });

  it.each([
    [flow(105, 7), true],
    [flow(140, 7), true],
    [flow(15, 1), true],
    [flow(104.3, 7), false],
    [flow(14.9, 1), false],
    [flow(0, 7), false],
    [flow(140, 0), false],
  ])("%o → %s", (value, noisy) => {
    expect(isNoisyFlow(value)).toBe(noisy);
  });

  it("no flow (a failed or malformed read) is not noisy", () => {
    expect(isNoisyFlow(null)).toBe(false);
  });
});

describe("readFlow: the one reader of GET /listings/flow", () => {
  const filters = { ...defaultFilters("rent_long", "tashkent"), rooms_min: 2 };

  it("asks /bff with the forecast query of the rules and the signal, and normalises the answer", async () => {
    state.calls.length = 0;
    const controller = new AbortController();
    await expect(readFlow(filters, DEFAULT_RULES, controller.signal)).resolves.toEqual(flow(140, 7));
    expect(state.calls).toEqual([
      { path: "listings/flow", query: toApiQuery(filters, { rules: DEFAULT_RULES }).toString(), signal: controller.signal },
    ]);
  });

  it.each([
    ["a failed answer", () => Promise.resolve({ ok: false, error: { kind: "offline" } })],
    ["a malformed answer", () => Promise.resolve({ ok: true, data: { week: "many", days: 7 } })],
    ["days: 0", () => Promise.resolve({ ok: true, data: { week: 3, days: 0 } })],
    ["a thrown error", () => Promise.reject(new Error("aborted"))],
  ])("%s gives null", async (_name, answer) => {
    state.answer = answer;
    await expect(readFlow(filters, DEFAULT_RULES)).resolves.toBeNull();
  });
});
