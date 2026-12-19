import type { LandingDeal } from "../landing-data";
import type { TashkentDistrict } from "./districts";
import { exampleDistricts } from "./examples";
import type { Flat } from "./pins";

export type Rooms = { min: number; max: number };
export type PhoneFilters = {
  deal: LandingDeal;
  rooms: Rooms | null;
  price: number | null;
  districts: readonly TashkentDistrict[];
  owner: "any" | "no_agents" | "owners";
};

/** The last room button, «4+», has no upper bound (BR-LND-011). */
export const MOST_ROOMS = 4;
export const pricePresets: Record<LandingDeal, readonly number[]> = {
  rent: [300, 400, 500, 600, 800, 1000, 1500],
  sale: [40_000, 60_000, 80_000, 100_000, 150_000, 200_000],
};

export const noFilters = (deal: LandingDeal): PhoneFilters => ({ deal, rooms: null, price: null, districts: [], owner: "any" });

/** What the show chooses in the sheet, and the radar of the radar tab (BR-LND-015, BR-LND-016). */
export const exampleFilters: PhoneFilters = {
  ...noFilters("rent"),
  rooms: { min: 2, max: 2 },
  districts: exampleDistricts,
  owner: "no_agents",
};

/** BR-LND-011: one number is exact, a second one makes a range, a repeated one clears. A third starts again. */
export function toggleRooms(rooms: Rooms | null, value: number): Rooms | null {
  if (rooms === null || (rooms.min !== rooms.max && value !== rooms.min && value !== rooms.max)) return { min: value, max: value };
  if (value === rooms.min || value === rooms.max) return null;
  return { min: Math.min(rooms.min, value), max: Math.max(rooms.max, value) };
}

/** «2», «2–3» or «3+». */
export function roomsLabel({ min, max }: Rooms): string {
  if (max === MOST_ROOMS) return `${min}+`;
  return min === max ? `${min}` : `${min}–${max}`;
}

export function matches(flat: Flat, { deal, rooms, price, districts, owner }: PhoneFilters): boolean {
  if (flat.deal !== deal) return false;
  if (rooms && (flat.rooms < rooms.min || (rooms.max < MOST_ROOMS && flat.rooms > rooms.max))) return false;
  if (price !== null && flat.price_usd > price) return false;
  if (districts.length > 0 && !districts.some((code) => code === flat.district?.code)) return false;
  if (owner === "no_agents") return flat.is_owner !== false;
  return owner === "any" || flat.is_owner === true;
}

/** BR-LND-010: one number of rooms from 1 to 3 has a wider choice of its own. */
export function pickFlats(flats: readonly Flat[], filters: PhoneFilters): Flat[] {
  const { rooms } = filters;
  const single = rooms !== null && rooms.min === rooms.max && rooms.min <= 3;
  return flats.filter((flat) => (single ? flat.in_rooms : flat.in_all) && matches(flat, filters));
}

export function sameFilters(a: PhoneFilters, b: PhoneFilters): boolean {
  return a.deal === b.deal && a.price === b.price && a.owner === b.owner
    && a.rooms?.min === b.rooms?.min && a.rooms?.max === b.rooms?.max
    && a.districts.length === b.districts.length && a.districts.every((code) => b.districts.includes(code));
}
