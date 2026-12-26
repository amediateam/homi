import { locales } from "@homi/config";
import brandWords from "@homi/i18n/brand-words.json";
import { afterEach, expect, it, vi } from "vitest";

import { cardTag, flatFacts, flatTitle, marketMark, sheetFooter } from "../lib/landing/market";
import { phoneMessages } from "../lib/landing/phoneMessages";
import { declutter, labelHalfWidth, mapSize, toPoints } from "../lib/landing/pins";
import { pins as apiPins } from "./fixtures/landing-data";

const { getPins, getShowcase } = vi.hoisted(() => ({ getPins: vi.fn(), getShowcase: vi.fn() }));
vi.mock("@/lib/cached-landing-data", () => ({ getPins, getShowcase }));

const { GET } = await import("../app/api/pins/route");
const { NextRequest } = await import("next/server");

afterEach(() => {
  getPins.mockReset();
  getShowcase.mockReset();
  vi.unstubAllEnvs();
});

const words = (key: string, values: Record<string, string | number> = {}) =>
  [key, ...Object.values(values)].join(" ");

it.each([
  ["good", -12.4, { text: "marketDelta −12%", kind: "good" }],
  ["high", 20, { text: "marketDelta +20%", kind: "high" }],
  ["no_repair", -5, { text: "marketDelta −5%", kind: "plain" }],
  ["same", -3, { text: "marketSame", kind: "plain" }],
  ["mixed", null, { text: "marketSame", kind: "plain" }],
  ["good", null, null],
  [null, -12, null],
])("marks the tone %s with delta %s", (tone, delta, mark) => {
  expect(marketMark(tone, delta, words)).toEqual(mark);
});

it("tags a flat below the market before its owner", () => {
  expect(cardTag({ tone: "good", is_owner: true }, words)).toBe("belowMarket");
  expect(cardTag({ tone: "same", is_owner: true }, words)).toBe("owner");
  expect(cardTag({ tone: null, is_owner: false }, words)).toBeNull();
  expect(cardTag({ tone: null, is_owner: null }, words)).toBeNull();
});

it("writes the facts it has", () => {
  expect(flatTitle(5, words)).toBe("flat 4");
  expect(flatFacts({ rooms: 2, area: 55, floor: 1, floors_total: 4 }, "ru", words)).toBe("flat 2 · area 55 · floorOf 1 4");
  expect(flatFacts({ rooms: 2, area: 55, floor: 1, floors_total: null }, "ru", words)).toBe("flat 2 · area 55 · floor 1");
  expect(flatFacts({ rooms: 2, area: null, floor: null, floors_total: 4 }, "ru", words)).toBe("flat 2");
});

it("counts the radar by the day from one a day, else by the week", () => {
  expect(sheetFooter({ count: 4100, per_day: 1 }, "en", words)).toEqual({ radar: "flowDay 1", show: "showN 4,100" });
  expect(sheetFooter({ count: 30, per_day: 0.5 }, "en", words)).toEqual({ radar: "flowWeek 4", show: "showN 30" });
  expect(sheetFooter({ count: 0, per_day: 0 }, "en", words)).toEqual({ radar: null, show: "show" });
});

it("leaves no label over another one and keeps the first pins", () => {
  const label = (pin: { label: string }) => pin.label;
  const chosen = { number: -1, x: 37, y: 53, label: "$550" };
  const pins = Array.from({ length: 200 }, (_, index) => ({
    number: index,
    x: (index * 37) % 100,
    y: (index * 53) % 100,
    label: index % 3 === 0 ? "$1 500" : "$600",
  }));
  const kept = declutter([chosen, ...pins], label);

  expect(kept.slice(0, 2)).toEqual([chosen, pins[0]]);
  expect(kept).not.toContain(pins[1]);
  expect(kept.length).toBeGreaterThan(20);
  const boxes = kept.map((pin) => ({ ...toPoints(pin), half: labelHalfWidth(pin.label) }));
  for (const [index, a] of boxes.entries()) {
    for (const b of boxes.slice(index + 1)) {
      expect(Math.abs(a.x - b.x) >= a.half + b.half || Math.abs(a.y - b.y) >= 32).toBe(true);
    }
  }
  expect(toPoints({ x: 100, y: 100 })).toEqual({ x: mapSize.width, y: mapSize.height });
});

it.each(locales)("gives the phone every word in %s without a legacy brand", (locale) => {
  const messages = phoneMessages(locale);
  for (const [key, text] of Object.entries(messages.phone)) expect(text, key).toBeTypeOf("string");
  const all = JSON.stringify(messages);
  for (const pattern of brandWords.patterns) expect(all).not.toMatch(new RegExp(pattern, "iu"));
});

const ask = (query: string) => GET(new NextRequest(`https://homi.example/api/pins/?${query}`));

it("answers the pins route with what the phone shows", async () => {
  vi.stubEnv("NEXT_PUBLIC_CDN_URL", "https://media.example.test");
  const [{ link, ...pin }] = apiPins.pins;
  const district = { code: "chilonzor", name: "Chilanzar" };
  const pins = [{ ...pin, district }, { ...pin, number: 6, in_all: false, in_rooms: true, district: null }, { ...pin, number: 7, in_all: false }];
  getPins.mockResolvedValue({ source: "stub", data: { ...apiPins, pins: pins.map((each) => ({ ...each, link, extra: "secret" })) } });
  const answer = await ask("deal=sale&locale=uz");
  expect(getPins).toHaveBeenCalledWith("uz", "sale", "route");
  expect(answer.status).toBe(200);
  expect(await answer.json()).toEqual({
    source: "stub",
    pins: pins.slice(0, 2),
  });
});

it.each([undefined, "https://other.example.test"])("sends no photo that the page may not show (media host %s)", async (host) => {
  vi.stubEnv("NEXT_PUBLIC_CDN_URL", host);
  getPins.mockResolvedValue({ source: "stub", data: { pins: [{ ...apiPins.pins[0], district: null }] } });
  expect((await (await ask("deal=rent&locale=ru")).json()).pins[0].photo_url).toBeNull();
});

it("uses the same route cache arguments for the sale showcase as for the phone", async () => {
  getShowcase.mockResolvedValue({ source: "stub", cards: [] });
  expect((await ask("deal=sale&locale=uz&view=showcase")).status).toBe(200);
  expect(getShowcase).toHaveBeenCalledExactlyOnceWith("uz", "sale", "route");
  expect(getPins).not.toHaveBeenCalled();
});

it.each([
  "", "deal=rent", "deal=buy&locale=ru", "deal=rent&locale=fr", "deal=rent&locale=__proto__",
  "deal=rent&locale=ru&view=showcase", "deal=sale&locale=ru&view=unknown", "deal=rent&locale=uz&view=",
  "deal=sale&locale=en&view=showcase&view=other", "deal=sale&deal=rent&locale=uz&view=showcase",
])("refuses %j without asking the API", async (query) => {
  const answer = await ask(query);
  expect(answer.status).toBe(400);
  expect(answer.headers.get("cache-control")).toBe("no-store");
  expect(getPins).not.toHaveBeenCalled();
  expect(getShowcase).not.toHaveBeenCalled();
});

it("answers 503 without data and lets no cache keep it", async () => {
  getPins.mockResolvedValue(null);
  const answer = await ask("deal=rent&locale=ru");
  expect(answer.status).toBe(503);
  expect(answer.headers.get("cache-control")).toBe("no-store");
});
