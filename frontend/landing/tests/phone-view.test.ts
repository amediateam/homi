import { describe, expect, it } from "vitest";

import { clampPan } from "../components/landing/phone/useMapPan";
import { exampleCards } from "../lib/landing/examples";
import {
  exampleFilters,
  matches,
  noFilters,
  type PhoneFilters,
  pickFlats,
  roomsLabel,
  sameFilters,
  toggleRooms,
} from "../lib/landing/phoneFilters";
import { type PhoneAction, phoneReducer, type PhoneView, scriptedView, startView } from "../lib/landing/phoneView";
import type { Flat } from "../lib/landing/pins";
import { filterBeat, LIVE, PIN_CHOSEN } from "../lib/motion/scene";

const flat = (change: Partial<Flat> = {}): Flat => ({ ...exampleCards[0], number: 1, is_owner: null, ...change });
const filters = (change: Partial<PhoneFilters>): PhoneFilters => ({ ...noFilters("rent"), ...change });
const exact = (rooms: number) => ({ min: rooms, max: rooms });

describe("the demo filters (BR-LND-011)", () => {
  it.each([
    ["nothing chosen", {}, {}, true],
    ["another deal", { deal: "sale" }, {}, false],
    ["the number of rooms", { rooms: exact(2) }, {}, true],
    ["too few rooms", { rooms: { min: 3, max: 4 } }, {}, false],
    ["too many rooms", { rooms: { min: 1, max: 3 } }, { rooms: 5 }, false],
    ["four means four or more", { rooms: exact(4) }, { rooms: 5 }, true],
    ["a range ending at four has no upper bound", { rooms: { min: 3, max: 4 } }, { rooms: 9 }, true],
    ["the price itself", { price: 550 }, {}, true],
    ["a lower price", { price: 500 }, {}, false],
    ["one of the districts", { districts: ["mirobod", "chilonzor"] }, {}, true],
    ["another district", { districts: ["mirobod"] }, {}, false],
    ["no district at all", { districts: ["mirobod"] }, { district: null }, false],
    ["no agents, unknown author", { owner: "no_agents" }, {}, true],
    ["no agents, an agent", { owner: "no_agents" }, { is_owner: false }, false],
    ["owners, unknown author", { owner: "owners" }, {}, false],
    ["owners, an owner", { owner: "owners" }, { is_owner: true }, true],
  ] as [string, Partial<PhoneFilters>, Partial<Flat>, boolean][])("%s", (_name, chosen, listing, kept) => {
    expect(matches(flat(listing), filters(chosen))).toBe(kept);
  });

  it("takes the wider choice for one number of rooms from 1 to 3 only (BR-LND-010)", () => {
    const flats = [flat({ rooms: 2, in_all: true, in_rooms: false }), flat({ number: 2, rooms: 2, in_all: false, in_rooms: true })];
    const numbers = (rooms: PhoneFilters["rooms"]) => pickFlats(flats, filters({ rooms })).map(({ number }) => number);
    expect(numbers(null)).toEqual([1]);
    expect(numbers(exact(2))).toEqual([2]);
    expect(numbers({ min: 1, max: 2 })).toEqual([1]);
  });

  it("makes a number, a range and nothing of the room buttons", () => {
    expect(toggleRooms(null, 2)).toEqual(exact(2));
    expect(toggleRooms(exact(2), 4)).toEqual({ min: 2, max: 4 });
    expect(toggleRooms(exact(4), 2)).toEqual({ min: 2, max: 4 });
    expect(toggleRooms(exact(2), 2)).toBeNull();
    expect(toggleRooms({ min: 2, max: 4 }, 4)).toBeNull();
    expect(toggleRooms({ min: 2, max: 4 }, 3)).toEqual(exact(3));
    expect([exact(2), { min: 2, max: 3 }, { min: 3, max: 4 }, exact(4)].map(roomsLabel)).toEqual(["2", "2–3", "3+", "4+"]);
  });

  it("knows the example's filters in any order of the districts", () => {
    expect(sameFilters(exampleFilters, { ...exampleFilters, districts: ["mirobod", "chilonzor"] })).toBe(true);
    expect(sameFilters(exampleFilters, { ...exampleFilters, price: 600 })).toBe(false);
    expect(sameFilters(exampleFilters, { ...exampleFilters, districts: ["chilonzor"] })).toBe(false);
    expect(matches(exampleCards[0], exampleFilters)).toBe(true);
  });
});

const play = (view: PhoneView, ...actions: PhoneAction[]) => actions.reduce(phoneReducer, view);

describe("the phone's state", () => {
  it("shows what the show says", () => {
    expect(scriptedView(null)).toMatchObject({ map: false, sheet: false });
    const open = scriptedView({ step: "filters", beat: filterBeat.open });
    expect(open).toMatchObject({ sheet: true, filters: noFilters("rent") });
    expect(scriptedView({ step: "filters", beat: filterBeat.firstDistrict }).filters)
      .toEqual(filters({ rooms: exact(2), districts: ["chilonzor"] }));
    expect(scriptedView({ step: "filters", beat: filterBeat.noAgents }).filters).toEqual(exampleFilters);
    expect(scriptedView({ step: "map", beat: 0 })).toMatchObject({ map: true, sheet: false, chosen: null });
    expect(scriptedView({ step: "map", beat: PIN_CHOSEN }).chosen).toBe(exampleCards[0]);
    expect(scriptedView({ step: "lock", beat: 0 }).chosen).toBe(exampleCards[0]);
  });

  it("gives the live map over as the show left it, and keeps the visitor's filters on a return", () => {
    const first = play(startView, { type: "enter", step: "map" });
    expect(first).toEqual(scriptedView({ step: "map", beat: LIVE }));
    const changed = play(first, { type: "filter", change: { owner: "owners" } }, { type: "tab", tab: "radar" });
    expect(play(changed, { type: "enter", step: "map" })).toMatchObject({ tab: "search", map: true, filters: { owner: "owners" } });
  });

  it("opens the sheet with the example's filters from its step", () => {
    expect(play(startView, { type: "enter", step: "filters" })).toMatchObject({ sheet: true, filters: exampleFilters });
  });

  it("drops the price with the deal, and a chosen flat that no longer fits", () => {
    const rent = play(startView, { type: "choose", flat: flat() }, { type: "filter", change: { price: 600 } });
    expect(rent.chosen?.number).toBe(1);
    expect(play(rent, { type: "filter", change: { price: 500 } }).chosen).toBeNull();
    const sale = play(rent, { type: "filter", change: { deal: "sale" } });
    expect(sale).toMatchObject({ chosen: null, filters: { deal: "sale", price: null } });
  });

  it("clears selection when the room pool changes in either direction", () => {
    const all = flat({ number: 100014, rooms: 3, in_rooms: false });
    const single = { type: "filter", change: { rooms: exact(3) } } as const;
    expect(play(startView, { type: "choose", flat: all }, single).chosen).toBeNull();
    const rooms = flat({ rooms: 3, in_all: false });
    expect(play(startView, single, { type: "choose", flat: rooms }, { type: "filter", change: { rooms: null } }).chosen).toBeNull();
  });

  it("keeps favourites by listing and deal, and the last opened first", () => {
    const [a, b] = [flat(), flat({ deal: "sale" })];
    const both = play(startView, { type: "favorite", flat: a }, { type: "favorite", flat: b });
    expect(both.favorites).toEqual([b, a]);
    expect(play(both, { type: "favorite", flat: a }).favorites).toEqual([b]);
    expect(play(startView, { type: "opened", flat: a }, { type: "opened", flat: b }, { type: "opened", flat: a }).seen).toEqual([a, b]);
  });

  it("opens the radar's feed with its filters", () => {
    const radar = play(startView, { type: "enter", step: "map" }, { type: "tab", tab: "radar" });
    expect(play(radar, { type: "radarFeed" })).toMatchObject({ tab: "search", map: false, filters: exampleFilters });
  });
});

it("never drags the map off the phone", () => {
  const plane = { left: -588, top: -369 };
  const viewport = { width: 390, height: 600 };
  expect(clampPan({ x: 40, y: -30 }, plane, viewport)).toEqual({ x: 40, y: -30 });
  expect(clampPan({ x: 9999, y: 9999 }, plane, viewport)).toEqual({ x: 588, y: 369 });
  expect(clampPan({ x: -9999, y: -9999 }, plane, viewport)).toEqual({ x: 390 - 1800 + 588, y: 600 - 1125 + 369 });
});
