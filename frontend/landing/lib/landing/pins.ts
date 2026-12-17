import type { SourceDriver } from "@homi/types";

/** The size of the map image in points; a pin's `x` and `y` are percentages of it. */
export const mapSize = { width: 1800, height: 1125 } as const;

type Place = { x: number; y: number };
export type PhonePin = Place & { number: number; price_usd: number; tone: string | null };
/** The answer of `app/api/pins`. */
export type PhonePins = { source: SourceDriver; pins: PhonePin[] };

const LABEL_HALF_HEIGHT = 16;

/** Half of a price label's width with its margin, in points (BR-LND-010). */
export function labelHalfWidth(label: string): number {
  return (label.length * 7.4 + 18) / 2 + 3;
}

export function toPoints({ x, y }: Place): Place {
  return { x: (x / 100) * mapSize.width, y: (y / 100) * mapSize.height };
}

/**
 * Drops every pin whose label would cover an earlier one. Pins keep the data's order; `first` (the chosen pin, the
 * example flat) always stays.
 */
export function declutter<T extends Place>(pins: readonly T[], labelOf: (pin: T) => string, first: readonly { at: Place; label: string }[] = []): T[] {
  const taken = first.map(({ at, label }) => ({ ...toPoints(at), half: labelHalfWidth(label) }));
  return pins.filter((pin) => {
    const box = { ...toPoints(pin), half: labelHalfWidth(labelOf(pin)) };
    const clash = taken.some((other) =>
      Math.abs(other.x - box.x) < other.half + box.half && Math.abs(other.y - box.y) < 2 * LABEL_HALF_HEIGHT);
    if (!clash) taken.push(box);
    return !clash;
  });
}
