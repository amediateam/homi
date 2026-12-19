import { filterBeat, PIN_CHOSEN, type Scene, type ShownStep } from "../motion/scene";
import { exampleCards } from "./examples";
import { exampleFilters, noFilters, type PhoneFilters, pickFlats } from "./phoneFilters";
import type { Flat } from "./pins";

export const phoneTabs = ["search", "favorites", "radar", "settings"] as const;
export type PhoneTab = (typeof phoneTabs)[number];

/** What the phone shows. The show gives it (`scriptedView`) until the phone is live, then the visitor does (D37). */
export type PhoneView = {
  tab: PhoneTab;
  map: boolean;
  sheet: boolean;
  filters: PhoneFilters;
  chosen: Flat | null;
  /** Kept in memory only (LND-008). */
  favorites: readonly Flat[];
  seen: readonly Flat[];
  radarOn: boolean;
};

export type PhoneAction =
  | { type: "enter"; step: ShownStep }
  | { type: "tab"; tab: PhoneTab }
  | { type: "map"; map: boolean }
  | { type: "sheet"; open: boolean }
  | { type: "filter"; change: Partial<PhoneFilters> }
  | { type: "choose"; flat: Flat | null }
  | { type: "opened"; flat: Flat }
  | { type: "favorite"; flat: Flat }
  | { type: "radar"; on: boolean }
  | { type: "radarFeed" };

const example = exampleCards[0];

export const startView: PhoneView = {
  tab: "search",
  map: false,
  sheet: false,
  filters: noFilters("rent"),
  chosen: example,
  favorites: [],
  seen: [],
  radarOn: true,
};

/** The screen of one moment of the show. */
export function scriptedView(scene: Scene | null): PhoneView {
  const step = scene?.step;
  const beat = scene?.beat ?? 0;
  const map = step === "map" || step === "lock";
  const at = (from: number) => step === "filters" && beat >= from;
  return {
    ...startView,
    map,
    sheet: step === "filters",
    chosen: step === "lock" || (map && beat >= PIN_CHOSEN) ? example : null,
    filters: {
      ...startView.filters,
      rooms: at(filterBeat.rooms) ? exampleFilters.rooms : null,
      districts: exampleFilters.districts.filter((_, index) => at(filterBeat.firstDistrict + index)),
      owner: at(filterBeat.noAgents) ? exampleFilters.owner : "any",
    },
  };
}

const has = (flats: readonly Flat[], { number, deal }: Flat) =>
  flats.some((flat) => flat.number === number && flat.deal === deal);
const without = (flats: readonly Flat[], { number, deal }: Flat) =>
  flats.filter((flat) => flat.number !== number || flat.deal !== deal);

export const isFavorite = (view: PhoneView, flat: Flat) => has(view.favorites, flat);

function withFilters(view: PhoneView, filters: PhoneFilters): PhoneView {
  const chosen = view.chosen && (pickFlats([view.chosen], filters)[0] ?? null);
  return { ...view, filters, chosen };
}

export function phoneReducer(view: PhoneView, action: PhoneAction): PhoneView {
  switch (action.type) {
    case "enter": {
      const next: PhoneView = { ...view, tab: "search", map: action.step === "map", sheet: action.step === "filters" };
      return action.step === "filters" ? withFilters(next, exampleFilters) : next;
    }
    case "tab":
      return { ...view, tab: action.tab };
    case "map":
      return { ...view, map: action.map };
    case "sheet":
      return { ...view, sheet: action.open };
    case "filter": {
      const { deal = view.filters.deal } = action.change;
      // The other deal has prices of another size (BR-LND-011).
      const price = deal === view.filters.deal ? view.filters.price : null;
      return withFilters(view, { ...view.filters, price, ...action.change });
    }
    case "choose":
      return { ...view, chosen: action.flat };
    case "opened":
      return { ...view, seen: [action.flat, ...without(view.seen, action.flat)] };
    case "favorite":
      return {
        ...view,
        favorites: isFavorite(view, action.flat)
          ? without(view.favorites, action.flat)
          : [action.flat, ...view.favorites],
      };
    case "radar":
      return { ...view, radarOn: action.on };
    case "radarFeed":
      return { ...withFilters(view, exampleFilters), tab: "search", map: false };
  }
}
