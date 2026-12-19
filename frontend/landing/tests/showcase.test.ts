import { NextRequest } from "next/server";
import { afterEach, expect, it, vi } from "vitest";

import { GET as pinsRoute } from "../app/api/pins/route";
import { GET as searchRoute } from "../app/api/showcase/route";
import { getShowcase } from "../lib/cached-landing-data";
import type { LandingPinsData } from "../lib/landing-data";
import { budgets, districtCounts, searchRedirect, showcaseRows } from "../lib/landing/showcase";
import { pins } from "./fixtures/landing-data";

vi.mock("next/cache", () => ({ cacheLife: vi.fn() }));

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllEnvs();
});

const media = "https://media.example.test";
const generated = Date.parse(pins.generated_at);
type Pin = LandingPinsData["pins"][number];
const pin: Pin = {
  ...pins.pins[0],
  point: "Do not show this",
  district: { code: "chilonzor", name: "Other name" },
  is_owner: true,
};
function rows(items: Pin[], now = generated) {
  return showcaseRows({
    source: "legacy", data: { ...pins, medians: [], pins: items },
  }, "ru", "rent", now, media).cards;
}

it("takes the ten freshest usable photos before applying any map selection", () => {
  const items = Array.from({ length: 12 }, (_, i) => ({
    ...pin, number: i + 1, age_min: 12 - i, in_all: false, in_rooms: false,
  }));
  expect(rows([
    { ...pin, photo_url: null, age_min: 0 },
    { ...pin, photo_url: media + ".invalid/1.jpg", age_min: 0 },
    ...items,
  ]).map(({ number }) => number)).toEqual([12, 11, 10, 9, 8, 7, 6, 5, 4, 3]);
  expect(rows([])).toEqual([]);
  expect(rows([{ ...pin, photo_url: null }])).toEqual([]);
});

it("uses the snapshot offset and elapsed whole minutes, never subtracting time from a future snapshot", () => {
  const age = (millis: number) => rows([pin], generated + millis)[0].age;
  expect(age(-3_600_000)).toBe("15 мин назад");
  expect(age(45 * 60_000 - 1)).toBe("59 мин назад");
  expect(age(45 * 60_000)).toBe("1 ч назад");
  expect(age(1425 * 60_000)).toBe("1 дн. назад");
});

it("uses short facts, prioritizes good, translates the district and never sends point, link or map data", () => {
  expect(rows([pin])[0]).toEqual({
    number: pin.number, photo: pin.photo_url, tag: "Ниже рынка", price: "$750", period: "/мес",
    facts: "3‑комн. · 63 м²", place: "Чиланзар", age: "15 мин назад",
  });
  expect(rows([{
    ...pin, tone: "high", rooms: 6, area: null, floor: 0, floors_total: 5,
    district: { code: null, name: "Local district" },
  }])[0]).toMatchObject({ tag: "Хозяин", facts: "4‑комн. · 0/5 эт.", place: "Local district" });
  expect(rows([{
    ...pin, tone: null, is_owner: null, district: null, floor: 3,
  }])[0]).toMatchObject({ tag: null, facts: "3‑комн. · 63 м² · 3 эт.", place: "" });
});

it("indexes positive counts by code, leaving zero and missing districts unlabelled", () => {
  expect(districtCounts([{ district_code: "uchtepa", count: 0 }, { district_code: "mirobod", count: 7 }]))
    .toEqual({ mirobod: 7 });
  expect(districtCounts([])).toEqual({});
  expect(districtCounts()).toEqual({});
});

it("keeps the five distinct budgets for each deal", () => {
  expect(budgets.rent).toEqual([300, 500, 700, 1000, 1500]);
  expect(budgets.sale).toEqual([50000, 80000, 100000, 150000, 250000]);
});

const bot = "homi_ci_bot";
const base = `https://t.me/${bot}`;

it.each([
  ["deal=rent&d=&rooms=&max=", "f_rent-ctashkent-web"],
  ["deal=rent&d=yunusobod&rooms=2&max=700&owners=1", "f_rent-ctashkent-dyunusobod-r2-m700-o-web"],
  ["deal=sale&d=chilanzar&rooms=4&max=250000", "f_sale-ctashkent-dchilonzor-r4-m250000-web"],
])("redirects a plain GET 303 to the configured bot with %s", (query, expected) => {
  vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", bot);
  const response = searchRoute(new NextRequest(`https://example.test/api/showcase/?${query}&url=https://other.test`));
  expect(response.status).toBe(303);
  expect(response.headers.get("Location")).toBe(`${base}?startapp=${expected}`);
  expect(response.headers.get("Cache-Control")).toBe("no-store");
});

it.each(["deal=other", "deal=rent&d=unknown", "deal=sale&max=700", "deal=rent&rooms=5", "deal=rent&owners=0"])(
  "falls back to the bot for an invalid search %s", (query) => {
    expect(searchRedirect(bot, new URLSearchParams(query))).toBe(`${base}?start=s_web`);
  },
);

const requestSale = () => pinsRoute(new NextRequest("https://example.test/api/pins/?deal=sale&locale=en&view=showcase"));

it("renders sale ages on the server for a pin outside the map, using only the allowed fields", async () => {
  vi.stubEnv("NEXT_PUBLIC_CDN_URL", media);
  vi.stubEnv("API_URL", "https://api.example.test/api/v1");
  vi.useFakeTimers();
  vi.setSystemTime(generated + 45 * 60_000);
  const data = { ...pins, pins: [{ ...pins.pins[0], in_all: false, price_usd: 80000, point: "Private" }] };
  const fetch = vi.fn().mockResolvedValue(Response.json({ success: true, data, meta: { source: "stub" } }));
  vi.stubGlobal("fetch", fetch);
  const response = await requestSale();
  expect(fetch).toHaveBeenCalledWith(new URL("https://api.example.test/api/v1/landing/pins?deal=sale"),
    expect.objectContaining({ headers: expect.objectContaining({ "Accept-Language": "en" }) }));
  expect(response.status).toBe(200);
  expect(response.headers.get("Cache-Control")).toBe("public, max-age=60");
  expect(await response.json()).toEqual({ source: "stub", cards: [{
    number: pin.number, photo: pin.photo_url, tag: "Below market", price: "$80,000", period: "",
    facts: "3‑room · 63 m²", place: "Chilanzar", age: "1 h ago",
  }] });
});

it("drops photos when there is no media host and fails closed on an unavailable sale response", async () => {
  vi.stubEnv("API_URL", "https://api.example.test/api/v1");
  vi.stubEnv("NEXT_PUBLIC_CDN_URL", undefined);
  vi.stubGlobal("fetch", vi.fn()
    .mockResolvedValueOnce(Response.json({ success: true, data: pins, meta: { source: "stub" } }))
    .mockResolvedValueOnce(new Response(null, { status: 503 })));
  expect(await getShowcase("ru", "rent")).toEqual({ source: "stub", cards: [] });
  const response = await requestSale();
  expect(response.status).toBe(503);
  expect(response.headers.get("Cache-Control")).toBe("no-store");
});
