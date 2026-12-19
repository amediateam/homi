import { expect, it } from "vitest";

import { liveCount } from "../components/landing/HeroCount";
import { formatMoney } from "../lib/landing/format";
import { type Median, savings, savingsRows, selectMedian, weeklyBargains } from "../lib/landing/savings";
import { live } from "./fixtures/landing-data";

it.each([
  [600, 480, 1440],
  [606, 480, 1512],
  [607, 490, 1404],
  [625, 500, 1500],
])("rounds the discounted rent for a median of %i before annualizing", (median, cheap, yearly) => {
  expect(savings(median)).toEqual({ cheap, yearly });
});

it("groups the yearly saving in Russian", () => {
  expect(formatMoney(savings(600).yearly, "ru")).toBe("$1\u00a0440");
});

const medians: Median[] = [
  { district_code: "chilonzor", rooms: 2, median_usd: 600, n: 60 },
  { district_code: "mirobod", rooms: 2, median_usd: 730, n: 20 },
  { district_code: "mirobod", rooms: 1, median_usd: 520, n: 50 },
  { district_code: "yunusobod", rooms: 1, median_usd: 450, n: 55 },
];

it("orders districts by the sum across valid rooms without changing the source", () => {
  const rows = savingsRows([
    ...medians,
    ...[0, 1.5, 4].map((rooms) => ({ ...medians[0], rooms, n: 300 })),
    ...[0, -1].map((median_usd) => ({ ...medians[0], median_usd, n: 300 })),
  ], false);
  expect(rows).toEqual([medians[1], medians[2], medians[0], medians[3]]);
  expect(savingsRows(medians, true)).toEqual(rows);
  expect(medians[0].district_code).toBe("chilonzor");
});

it("defaults to two rooms in Chilonzor, keeps the chosen district or falls back to the first of that size", () => {
  const rows = savingsRows(medians, false);
  expect(selectMedian(rows)).toEqual(medians[0]);
  expect(selectMedian(rows, 1, "yunusobod")).toEqual(medians[3]);
  expect(selectMedian(rows, 1, "chilonzor")).toEqual(medians[2]);
  expect(selectMedian(rows, 2, "yunusobod")).toEqual(medians[1]);
  expect(selectMedian([medians[3]])).toEqual(medians[3]);
  expect(selectMedian([])).toBeUndefined();
});

it("uses audited examples only for a missing snapshot with DEV-039 off", () => {
  expect(savingsRows(null, false).map(({ median_usd }) => median_usd)).toEqual([500, 600, 650]);
  expect(savingsRows(null, true)).toEqual([]);
  expect(savingsRows([], false)).toEqual([]);
});

it.each([[null, null], [0, null], [99, null], [100, 100], [1241, 1241]])(
  "shows the weekly bargain count only from 100 (%s)", (count, expected) => {
    expect(weeklyBargains(count)).toBe(expected);
  },
);

it.each([
  [120, 450, { count: 120, period: "day" }],
  [100, 450, { count: 100, period: "day" }],
  [80, 450, { count: 450, period: "week" }],
  [99, 100, { count: 100, period: "week" }],
  [99, 99, null],
] as const)("uses the live counter rule for %i today and %i this week", (day, week, expected) => {
  expect(liveCount({ source: "stub", data: { ...live, day, week, latest: [], showcase: { rent: [], sale: [] } } })).toEqual(expected);
});
