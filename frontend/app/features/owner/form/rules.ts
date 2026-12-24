import type { OwnerForm, OwnerPhoto } from "../normalize";

/**
 * The pure rules of the owner questionnaire (WP-81, SCR-052; BR-APP-080 couplings, BR-APP-081 the «Дальше» gate, the
 * floor rule, the inside-the-box pre-check of the place). No React, no browser API.
 */

/** The longest text of a number field: six characters, seven for the floor (`03` BR-APP-080). */
export const NUMBER_FIELD_MAX = 6;
export const FLOOR_FIELD_MAX = 7;
/** The price field: digits only, at most 12 (`PriceInput`). */
export const PRICE_DIGITS_MAX = 12;
export const LANDMARK_MAX = 120;
export const DESCRIPTION_MAX = 600;

/** The rectangle of Uzbekistan the client checks a point against before any request (lat 37–46, lon 55–74). */
export function inUzbekistanBox(lat: number, lon: number): boolean {
  return lat >= 37 && lat <= 46 && lon >= 55 && lon <= 74;
}

/** The bounds of the server's checks (WP-80 `UpdateOwnerListingRequest`): a value outside them is never sent. */
export const AREA_MIN = 5;
export const AREA_MAX = 1000;
export const FLOOR_MIN = -3;
export const FLOOR_MAX = 99;
export const FLOORS_MAX = 99;

/** «Площадь» as typed: a decimal with a point or a comma, 5 … 1000, one decimal kept; anything else is `null`. */
export function parseArea(text: string): number | null {
  const value = text.trim().replace(",", ".");
  if (!/^\d+(?:\.\d+)?$/.test(value)) {
    return null;
  }
  const area = Math.round(Number(value) * 10) / 10;
  return area >= AREA_MIN && area <= AREA_MAX ? area : null;
}

/**
 * «Этаж» as typed: a whole number, or «a/b», which also gives the number of floors (`03` SCR-052); a floor may be
 * zero or below (a ground floor, a basement), the floors are above 0. Anything else is `null`.
 */
export function parseFloor(text: string): { floor: number; floors: number | null } | null {
  const match = /^\s*(-?\d{1,3})\s*(?:\/\s*(\d{1,3}))?\s*$/.exec(text);
  if (match === null) {
    return null;
  }
  const floor = Number(match[1]);
  const floors = match[2] === undefined ? null : Number(match[2]);
  if (floor < FLOOR_MIN || floor > FLOOR_MAX || (floors !== null && (floors < 1 || floors > FLOORS_MAX))) {
    return null;
  }
  return { floor, floors };
}

/**
 * A whole number typed outside the server's bounds («1500» m², floor «120»): the field is marked invalid, since the
 * value is not sent and the saved one stays. An area below the minimum («4» on the way to «45») counts only once the
 * field is left (`settled`); a half-typed number («45,») never does. More digits only take a floor further out.
 */
export function areaOutOfRange(text: string, settled: boolean): boolean {
  if (!/^\s*\d+(?:[.,]\d+)?\s*$/.test(text) || parseArea(text) !== null) {
    return false;
  }
  return settled || Number(text.trim().replace(",", ".")) > AREA_MAX;
}

export function floorOutOfRange(text: string): boolean {
  return /^\s*-?\d{1,3}\s*(?:\/\s*\d{1,3})?\s*$/.test(text) && parseFloor(text) === null;
}

/** The floor is above the floors of the building: both are held back from a save, and «Дальше» refuses. */
export function floorAboveFloors(form: Pick<OwnerForm, "floor" | "floors_total">): boolean {
  return form.floor !== null && form.floors_total !== null && form.floor > form.floors_total;
}

/** A change of one field and what it couples (BR-APP-080, DEV-058). */
export type FormChange = Partial<OwnerForm>;

/**
 * The fields a change of `key` also sets: a price sets its currency (the one shown), `room` and `rooms` exclude each
 * other, another city clears the district and the point (DEV-058; the caller offers «Вернуть»). Clearing the
 * landmark keeps the point.
 */
export function couple(form: OwnerForm, change: FormChange): FormChange {
  const out: FormChange = { ...change };
  if ("price" in change && change.price !== null && !("currency" in change)) {
    out.currency = form.currency;
  }
  if (change.room === true) {
    out.rooms = null;
  }
  if ("rooms" in change && change.rooms !== null) {
    out.room = false;
  }
  if ("city" in change && change.city !== form.city) {
    out.district_code = null;
    out.lat = null;
    out.lon = null;
  }
  return out;
}

/** The defaults a new draft takes: the profile's city when the draft has none. */
export function defaultsFor(form: OwnerForm, profileCity: string | null): FormChange {
  return form.city === null && profileCity !== null ? { city: profileCity } : {};
}

/** What is wrong with a monthly rent (WP-90, BR-APP-125, DEC-119): dollars typed as sum, a sale price, or a typo. */
export type PriceIssue = "sum" | "sale" | "range";

/**
 * Legacy's table of an implausible monthly rent (`OwnerForm.jsx` of `index-BWBs2Kjq`, `PRICE_RANGE` and
 * `priceIssue`), exported so WP-84's server rule is checked against the same numbers (DEC-119): in dollars from
 * `sumFrom` it is sum, from `saleFrom` a sale; in sum from `saleFrom`, or between `saleBand` (a sale price typed in
 * dollars into the sum field), a sale; outside `range` a typo. The upper ends of `range` are kept as legacy has them,
 * though the sale rules come first.
 */
export const PRICE_RULES = {
  USD: { sumFrom: 1_000_000, saleFrom: 10_000, saleBand: null, range: [10, 50_000] },
  UZS: { sumFrom: null, saleFrom: 120_000_000, saleBand: [10_000, 99_999], range: [100_000, 500_000_000] },
} as const satisfies Record<
  OwnerForm["currency"],
  { sumFrom: number | null; saleFrom: number; saleBand: readonly [number, number] | null; range: readonly [number, number] }
>;

/** The issue of `price` in `currency`, or `null` when it is plausible or not entered (0 or none). */
export function priceIssue(price: number | null, currency: OwnerForm["currency"]): PriceIssue | null {
  if (price === null || price <= 0) {
    return null;
  }
  const rules = PRICE_RULES[currency];
  if (rules.sumFrom !== null && price >= rules.sumFrom) {
    return "sum";
  }
  if (price >= rules.saleFrom || (rules.saleBand !== null && price >= rules.saleBand[0] && price <= rules.saleBand[1])) {
    return "sale";
  }
  return price < rules.range[0] || price > rules.range[1] ? "range" : null;
}

/**
 * The issue the hint under the price shows (legacy's focus rule): while the field has focus only `sum` and `sale` in
 * dollars; once it lost the focus, or once «Дальше» asked for the missing parts, any.
 */
export function shownPriceIssue(price: number | null, currency: OwnerForm["currency"], focused: boolean, asked: boolean): PriceIssue | null {
  const issue = priceIssue(price, currency);
  if (issue === null) {
    return null;
  }
  return !focused || asked || (currency === "USD" && issue !== "range") ? issue : null;
}

/** What «Дальше» needs (BR-APP-081), in the order of `own.need.*`. */
export type Need = "city" | "place" | "rooms" | "price" | "photos";

/**
 * The missing parts of the form, in their order: a city, a place (a district, a landmark or a point), rooms or
 * «Комната», a plausible price (with its currency, always set; `priceIssue`, WP-90) and at least one photo. The floor
 * rule is separate (`floorAboveFloors`).
 */
export function missingParts(form: OwnerForm, photos: readonly OwnerPhoto[]): Need[] {
  const needs: Need[] = [];
  if (form.city === null) {
    needs.push("city");
  }
  if (form.district_code === null && form.landmark === null && (form.lat === null || form.lon === null)) {
    needs.push("place");
  }
  if (!form.room && (form.rooms === null || form.rooms <= 0)) {
    needs.push("rooms");
  }
  if (form.price === null || form.price <= 0 || priceIssue(form.price, form.currency) !== null) {
    needs.push("price");
  }
  if (photos.length === 0) {
    needs.push("photos");
  }
  return needs;
}

/** The fields a need highlights (`data-focus` tokens of the sections). */
export const NEED_FIELDS: Record<Need, readonly string[]> = {
  city: ["city"],
  place: ["district_code", "landmark"],
  rooms: ["rooms"],
  price: ["price"],
  photos: ["photos"],
};

/**
 * The fields a `422` key highlights: `floor` both floor fields, `rooms` the rooms and «Комната» (a published listing
 * keeps one of the two, and either may be the field sent), `point` both coordinates (the place).
 */
export function fieldsOfError(key: string): string[] {
  if (key === "floor" || key === "floors_total") {
    return ["floor", "floors_total"];
  }
  if (key === "rooms" || key === "room") {
    return ["rooms", "room"];
  }
  if (key === "point" || key === "lat" || key === "lon") {
    return ["lat", "lon"];
  }
  return [key];
}
