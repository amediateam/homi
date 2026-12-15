import { describe, expect, it } from "vitest";

import { decodeLaunchFilter, defaultFilters, encodeLaunchFilter, filtersFromLaunch, type LaunchFilter, toSearchParams } from "../src";

const rent: LaunchFilter = { deal: "rent", city: "tashkent" };
const city = { code: "tashkent", districts: [{ code: "yunusobod" }, { code: "mirzo_ulugbek" }] };

describe("Telegram launch filters (WP-62)", () => {
  it("round trips all the fields and preserves their order", () => {
    const launch: LaunchFilter = { ...rent, district: "yunusobod", rooms: 2, priceMax: 700, ownersOnly: true, source: "web" };
    const param = encodeLaunchFilter(launch);
    expect(param).toBe("f_rent-ctashkent-dyunusobod-r2-m700-o-web");
    expect(decodeLaunchFilter(param)).toEqual(launch);
    expect(filtersFromLaunch(launch, city)).toEqual({
      ...defaultFilters(), districts: ["yunusobod"], rooms_min: 2, rooms_max: 2, price_max: 700, owner: "owners",
    });
  });

  it("opens the default rent search with only the deal and city", () => {
    expect(encodeLaunchFilter(rent)).toBe("f_rent-ctashkent");
    expect(decodeLaunchFilter("f_rent-ctashkent")).toEqual(rent);
    expect(filtersFromLaunch(rent, city)).toEqual(defaultFilters());
  });

  it("opens the longest showcase form with sale and 4+ rooms", () => {
    const param = "f_sale-ctashkent-dmirzo_ulugbek-r4-m250000-o-web";
    expect(param).toHaveLength(48);
    const launch = decodeLaunchFilter(param)!;
    expect(launch).toEqual({ deal: "sale", city: "tashkent", district: "mirzo_ulugbek", rooms: 4, priceMax: 250000, ownersOnly: true, source: "web" });
    expect(encodeLaunchFilter(launch)).toBe(param);
    const filters = filtersFromLaunch(launch, city)!;
    expect(filters).toMatchObject({ deal: "sale", rooms_min: 4, rooms_max: null });
    expect(toSearchParams(filters).has("sort")).toBe(false);
  });

  it.each([
    "rent-ctashkent", "f_buy-ctashkent", "f_rent", "f_rent--r2", "f_rent-c1tashkent", "f_rent-ct-r2",
    `f_rent-ctashkent-r2-web-${"x".repeat(41)}`,
    "f_rent-ctashkent-r2-web-?", "f_rent-ctashkent-r2-web-\n",
  ])("rejects %j before reading the optional fields", (param) => {
    expect(decodeLaunchFilter(param)).toBeNull();
  });

  it.each([
    ["-r2-extra-m700-o-web", { rooms: 2 }],
    ["-r2-r3-m700-o-web", { rooms: 2 }],
    ["-m700-r2-o-web", { priceMax: 700 }],
    ["-dyunusobod-r5-m700-web", { district: "yunusobod" }],
    ["-r2-m0700-o-web", { rooms: 2 }],
    ["-r2-m10000000-o-web", { rooms: 2 }],
    ["-dYunusobod-r2-web", {}],
    ["--web", {}],
    ["-web-extra", { source: "web" }],
  ] as const)("keeps only the ordered prefix of %s", (suffix, fields) => {
    expect(decodeLaunchFilter(`f_rent-ctashkent${suffix}`)).toEqual({ ...rent, ...fields });
  });

  it.each([{ rooms: 5 }, { rooms: 1.5 }, { priceMax: 0 }, { priceMax: 10_000_000 }, { city: "a" }, { district: "bad-code" }])(
    "throws for a field outside the grammar (%j)", (field) => {
      expect(() => encodeLaunchFilter({ ...rent, ...field })).toThrow(RangeError);
    },
  );

  it("accepts exactly 64 characters and rejects longer totals built from valid fields", () => {
    const longCity = "a".repeat(31);
    const exact = encodeLaunchFilter({ ...rent, city: longCity, district: "d".repeat(23) });
    expect(exact).toHaveLength(64);
    expect(decodeLaunchFilter(exact)).toEqual({ ...rent, city: longCity, district: "d".repeat(23) });
    expect(() => encodeLaunchFilter({ ...rent, city: longCity, district: "d".repeat(24) })).toThrow(RangeError);
  });

  it("requires the reference city and drops an unknown district", () => {
    const launch = { ...rent, district: "chilanzar" };
    expect(filtersFromLaunch(launch, city)).toEqual(defaultFilters());
    expect(filtersFromLaunch(launch, null)).toBeNull();
    expect(filtersFromLaunch(launch, { ...city, code: "andijan" })).toBeNull();
  });
});
