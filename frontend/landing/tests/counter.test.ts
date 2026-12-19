import { expect, it } from "vitest";

import { COUNT_MS, countAt, liveCount } from "../lib/landing/counter";
import { live } from "./fixtures/landing-data";

it.each([
  [120, 450, { count: 120, period: "day" }],
  [100, 450, { count: 100, period: "day" }],
  [80, 450, { count: 450, period: "week" }],
  [99, 100, { count: 100, period: "week" }],
  [99, 99, null],
] as const)("uses the live counter rule for %i today and %i this week", (day, week, expected) => {
  expect(liveCount({ source: "stub", data: { ...live, day, week, latest: [], showcase: { rent: [], sale: [] } } })).toEqual(expected);
});

it("hides the live count without a snapshot", () => {
  expect(liveCount(null)).toBeNull();
});

it("rounds an ease-out cubic count and clamps it to the 1.2 second interval", () => {
  expect(COUNT_MS).toBe(1200);
  expect(countAt(121, -1)).toBe(0);
  expect(countAt(121, 0)).toBe(0);
  expect(countAt(121, 600)).toBe(106);
  expect(countAt(121, 1200)).toBe(121);
  expect(countAt(121, 1500)).toBe(121);
});

it("never decreases during the count-up", () => {
  for (let elapsed = 0; elapsed < COUNT_MS; elapsed += 16) {
    expect(countAt(121, elapsed + 16)).toBeGreaterThanOrEqual(countAt(121, elapsed));
  }
});
