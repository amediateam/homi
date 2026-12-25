import { describe, expect, it } from "vitest";

import {
  areaOutOfRange,
  couple,
  defaultsFor,
  fieldsOfError,
  floorAboveFloors,
  floorOutOfRange,
  inUzbekistanBox,
  missingParts,
  parseArea,
  parseFloor,
  PRICE_RULES,
  priceIssue,
  shownPriceIssue,
} from "@/features/owner/form/rules";
import { normalizeForm } from "@/features/owner/normalize";

const PHOTO = { id: "01JF0000000000000000000101", url: "https://cdn.test/1.jpg" };
const COMPLETE = normalizeForm({ city: "tashkent", district_code: "yunusobod", rooms: 2, price: 600, currency: "USD" });

describe("owner form rules (WP-81, SCR-052)", () => {
  it("checks a point against the rectangle of Uzbekistan", () => {
    expect(inUzbekistanBox(41.31, 69.24)).toBe(true);
    expect(inUzbekistanBox(37, 55)).toBe(true);
    expect(inUzbekistanBox(46.01, 69)).toBe(false);
    expect(inUzbekistanBox(41, 74.5)).toBe(false);
    expect(inUzbekistanBox(55.75, 37.62)).toBe(false);
  });

  it("parses «Площадь» with a point or a comma, one decimal kept, above 0", () => {
    expect(parseArea("45,5")).toBe(45.5);
    expect(parseArea("54")).toBe(54);
    expect(parseArea(" 33.25 ")).toBe(33.3);
    for (const text of ["", "0", "0,0", "abc", "4,5,6", "-3", "1e3", "4,9", "1000,1", "123456"]) {
      expect(parseArea(text), text).toBeNull();
    }
  });

  it("parses «Этаж» as a number or «a/b», which also gives the floors", () => {
    expect(parseFloor("4")).toEqual({ floor: 4, floors: null });
    expect(parseFloor("5/9")).toEqual({ floor: 5, floors: 9 });
    expect(parseFloor(" 5 / 9 ")).toEqual({ floor: 5, floors: 9 });
    expect(parseFloor("0")).toEqual({ floor: 0, floors: null });
    expect(parseFloor("-1")).toEqual({ floor: -1, floors: null });
    // The server's bounds: a floor −3 … 99, the floors 1 … 99 (first review).
    for (const text of ["", "a", "5/0", "5/", "/9", "1.5", "1234", "-4", "100", "5/100", "999/999"]) {
      expect(parseFloor(text), text).toBeNull();
    }
    expect(parseFloor("-3")).toEqual({ floor: -3, floors: null });
  });

  it("marks a whole number outside the bounds, not a half-typed one (round 2)", () => {
    expect(["3", "1500", "4,9"].map((text) => areaOutOfRange(text, true))).toEqual([true, true, true]);
    // While typing only a number above the maximum is marked: «4» may become «45».
    expect(["4", "1500"].map((text) => areaOutOfRange(text, false))).toEqual([false, true]);
    expect(["45,", "", "abc", "45"].map((text) => areaOutOfRange(text, true))).toEqual([false, false, false, false]);
    expect(["120", "5/100", "-4"].map(floorOutOfRange)).toEqual([true, true, true]);
    expect(["5/", "", "5/9", "-3"].map(floorOutOfRange)).toEqual([false, false, false, false]);
  });

  it("knows a floor above the floors", () => {
    expect(floorAboveFloors({ floor: 10, floors_total: 9 })).toBe(true);
    expect(floorAboveFloors({ floor: 9, floors_total: 9 })).toBe(false);
    expect(floorAboveFloors({ floor: null, floors_total: 9 })).toBe(false);
  });

  it("couples: a price sets its currency, room and rooms exclude each other, another city clears district and point", () => {
    const form = normalizeForm({ city: "tashkent", district_code: "yunusobod", lat: 41.3, lon: 69.2, rooms: 2, currency: "UZS" });
    expect(couple(form, { price: 5_000_000 })).toEqual({ price: 5_000_000, currency: "UZS" });
    expect(couple(form, { room: true })).toEqual({ room: true, rooms: null });
    expect(couple(form, { rooms: 3 })).toEqual({ rooms: 3, room: false });
    expect(couple(form, { city: "samarkand" })).toEqual({ city: "samarkand", district_code: null, lat: null, lon: null });
    expect(couple(form, { city: "tashkent" })).toEqual({ city: "tashkent" });
    // DEV-058: clearing the address text keeps the point.
    expect(couple(form, { landmark: null })).toEqual({ landmark: null });
  });

  it("a draft without a city takes the profile's", () => {
    expect(defaultsFor(normalizeForm({}), "tashkent")).toEqual({ city: "tashkent" });
    expect(defaultsFor(normalizeForm({ city: "bukhara" }), "tashkent")).toEqual({});
    expect(defaultsFor(normalizeForm({}), null)).toEqual({});
  });

  it("names the missing parts in their order; a district, a landmark or a point is a place; «Комната» counts as rooms", () => {
    expect(missingParts(normalizeForm({}), [])).toEqual(["city", "place", "rooms", "price", "photos"]);
    expect(missingParts(COMPLETE, [PHOTO])).toEqual([]);
    expect(missingParts({ ...COMPLETE, district_code: null, landmark: "Мегапланет" }, [PHOTO])).toEqual([]);
    expect(missingParts({ ...COMPLETE, district_code: null, lat: 41.3, lon: 69.2 }, [PHOTO])).toEqual([]);
    expect(missingParts({ ...COMPLETE, district_code: null, lat: 41.3 }, [PHOTO])).toEqual(["place"]);
    expect(missingParts({ ...COMPLETE, rooms: null, room: true }, [PHOTO])).toEqual([]);
    expect(missingParts(COMPLETE, [])).toEqual(["photos"]);
  });

  it("maps a 422 key to the fields it highlights", () => {
    expect(fieldsOfError("floor")).toEqual(["floor", "floors_total"]);
    expect(fieldsOfError("point")).toEqual(["lat", "lon"]);
    expect(fieldsOfError("rooms")).toEqual(["rooms", "room"]);
    expect(fieldsOfError("price")).toEqual(["price"]);
  });

  it("adds the price to the missing parts while it is implausible (WP-90, DEC-119)", () => {
    expect(missingParts({ ...COMPLETE, price: 1_000_000 }, [PHOTO])).toEqual(["price"]);
    expect(missingParts({ ...COMPLETE, price: 5 }, [PHOTO])).toEqual(["price"]);
    expect(missingParts({ ...COMPLETE, price: 7_000_000, currency: "UZS" }, [PHOTO])).toEqual([]);
    expect(missingParts({ ...COMPLETE, price: 50_000, currency: "UZS" }, [PHOTO])).toEqual(["price"]);
  });
});

describe("the price check of the owner form (WP-90, BR-APP-125, DEC-119)", () => {
  it.each([
    [null, "USD", null],
    [0, "USD", null],
    [9, "USD", "range"],
    [10, "USD", null],
    [600, "USD", null],
    [9_999, "USD", null],
    [10_000, "USD", "sale"],
    [999_999, "USD", "sale"],
    [1_000_000, "USD", "sum"],
    [7_000_000, "USD", "sum"],
    [null, "UZS", null],
    [9_999, "UZS", "range"],
    [10_000, "UZS", "sale"],
    [99_999, "UZS", "sale"],
    [100_000, "UZS", null],
    [7_000_000, "UZS", null],
    [119_999_999, "UZS", null],
    [120_000_000, "UZS", "sale"],
    [900_000_000, "UZS", "sale"],
  ] as const)("%s %s → %s", (price, currency, issue) => {
    expect(priceIssue(price, currency)).toBe(issue);
  });

  it("keeps legacy's table, so WP-84's server rule can be checked against it", () => {
    expect(PRICE_RULES).toEqual({
      USD: { sumFrom: 1_000_000, saleFrom: 10_000, saleBand: null, range: [10, 50_000] },
      UZS: { sumFrom: null, saleFrom: 120_000_000, saleBand: [10_000, 99_999], range: [100_000, 500_000_000] },
    });
  });

  it("while the field has focus shows only sum and sale in dollars; after the blur or «Дальше» any", () => {
    expect(shownPriceIssue(2_000_000, "USD", true, false)).toBe("sum");
    expect(shownPriceIssue(20_000, "USD", true, false)).toBe("sale");
    expect(shownPriceIssue(5, "USD", true, false)).toBeNull();
    expect(shownPriceIssue(50_000, "UZS", true, false)).toBeNull();
    expect(shownPriceIssue(5_000, "UZS", true, false)).toBeNull();

    expect(shownPriceIssue(5, "USD", false, false)).toBe("range");
    expect(shownPriceIssue(50_000, "UZS", false, false)).toBe("sale");
    expect(shownPriceIssue(5_000, "UZS", true, true)).toBe("range");
    expect(shownPriceIssue(600, "USD", false, true)).toBeNull();
    expect(shownPriceIssue(null, "USD", false, true)).toBeNull();
  });
});
