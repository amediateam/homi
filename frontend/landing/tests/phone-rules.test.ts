import { locales } from "@homi/config";
import brandWords from "@homi/i18n/brand-words.json";
import { afterEach, expect, it, vi } from "vitest";

import { cardTag, flatFacts, flatTitle, marketMark, sheetFooter } from "../lib/landing/market";
import { phoneMessages } from "../lib/landing/phoneMessages";
import { declutter, labelHalfWidth, mapSize, toPoints } from "../lib/landing/pins";
import { pins as apiPins } from "./fixtures/landing-data";

const getPins = vi.hoisted(() => vi.fn());
vi.mock("@/lib/cached-landing-data", () => ({ getPins }));

const { GET } = await import("../app/api/pins/route");
const { NextRequest } = await import("next/server");

afterEach(() => getPins.mockReset());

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
});

it("leaves no label over another one and keeps the first pins", () => {
  const label = (pin: { label: string }) => pin.label;
  const pins = Array.from({ length: 200 }, (_, index) => ({
    number: index,
    x: (index * 37) % 100,
    y: (index * 53) % 100,
    label: index % 3 === 0 ? "$1 500" : "$600",
  }));
  const chosen = { at: { x: 37, y: 53 }, label: "$550" };
  const kept = declutter(pins, label, [chosen]);

  expect(kept[0]).toBe(pins[0]);
  expect(kept).not.toContain(pins[1]);
  expect(kept.length).toBeGreaterThan(20);
  const boxes = [...kept.map((pin) => ({ ...toPoints(pin), half: labelHalfWidth(pin.label) })),
    { ...toPoints(chosen.at), half: labelHalfWidth(chosen.label) }];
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

it("answers the pins route with what the map draws", async () => {
  const [pin] = apiPins.pins;
  getPins.mockResolvedValue({ source: "stub", data: { ...apiPins, pins: [pin, { ...pin, number: 7, in_all: false }] } });
  const answer = await ask("deal=sale&locale=uz");
  expect(getPins).toHaveBeenCalledWith("uz", "sale");
  expect(answer.status).toBe(200);
  expect(await answer.json()).toEqual({
    source: "stub",
    pins: [{ number: 125001, x: 45, y: 40, price_usd: 750, tone: "good" }],
  });
});

it.each(["", "deal=rent", "deal=buy&locale=ru", "deal=rent&locale=fr", "deal=rent&locale=__proto__"])("refuses %j without asking the API", async (query) => {
  const answer = await ask(query);
  expect(answer.status).toBe(400);
  expect(answer.headers.get("cache-control")).toBe("no-store");
  expect(getPins).not.toHaveBeenCalled();
});

it("answers 503 without data and lets no cache keep it", async () => {
  getPins.mockResolvedValue(null);
  const answer = await ask("deal=rent&locale=ru");
  expect(answer.status).toBe(503);
  expect(answer.headers.get("cache-control")).toBe("no-store");
});
