import type { SourceDriver } from "@homi/types";

import type { LandingDeal } from "../landing-data";
import type { TashkentDistrict } from "./districts";

/** The size of the map image in points; a pin's `x` and `y` are percentages of it. */
export const mapSize = { width: 1800, height: 1125 } as const;

export type Place = { x: number; y: number };
/** A listing as the phone shows it on the map and on a card. */
export type PhonePin = Place & {
  number: number;
  rooms: number;
  price_usd: number;
  delta_pct: number | null;
  tone: string | null;
  area: number | null;
  floor: number | null;
  floors_total: number | null;
  district: { code: TashkentDistrict | null; name: string } | null;
  point: string | null;
  photo_url: string | null;
  age_min: number;
  is_owner: boolean | null;
  /** In the choice for the whole map, and in the wider one for a single number of rooms (BR-LND-010). */
  in_all: boolean;
  in_rooms: boolean;
};
/** The answer of `app/api/pins`. */
export type PhonePins = { source: SourceDriver; pins: PhonePin[] };
/** Saved cards retain their origin even after switching deals. Examples have no source. */
export type Flat = PhonePin & { deal: LandingDeal; source?: SourceDriver };

const LABEL_HALF_HEIGHT = 16;

/** Half of a price label's width with its margin, in points (BR-LND-010). */
export function labelHalfWidth(label: string): number {
  return (label.length * 7.4 + 18) / 2 + 3;
}

export function toPoints({ x, y }: Place): Place {
  return { x: (x / 100) * mapSize.width, y: (y / 100) * mapSize.height };
}

/** Drops every pin whose label would cover an earlier one, so the first pins always stay. */
export function declutter<T extends Place>(pins: readonly T[], labelOf: (pin: T) => string): T[] {
  const taken: (Place & { half: number })[] = [];
  return pins.filter((pin) => {
    const box = { ...toPoints(pin), half: labelHalfWidth(labelOf(pin)) };
    const clash = taken.some((other) =>
      Math.abs(other.x - box.x) < other.half + box.half && Math.abs(other.y - box.y) < 2 * LABEL_HALF_HEIGHT);
    if (!clash) taken.push(box);
    return !clash;
  });
}
