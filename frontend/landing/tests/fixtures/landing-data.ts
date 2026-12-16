import type { components } from "@homi/types";

type Schemas = components["schemas"];
const generatedAt = "2026-12-15T08:45:00Z";
const listing = {
  number: 125001,
  rooms: 3,
  price_usd: 750,
  delta_pct: -12,
  tone: "good",
  district: { code: "chilanzar", name: "Chilanzar" },
  area: 63,
  link: "https://t.me/homi_example_bot?startapp=l_125001-web",
};

export const live = {
  now: "2026-12-15T09:00:00Z",
  generated_at: generatedAt,
  day: 110,
  week: 810,
  latest: [{ ...listing, seen_at: "2026-12-15T08:40:00Z" }],
  sheet: { all: { count: 4100, per_day: 140 }, demo: { count: 300, per_day: 11.5 } },
  showcase: {
    rent: [
      { district_code: "chilanzar", count: 42 },
      { district_code: "fixture_unknown", count: 13 },
    ],
    sale: [{ district_code: "yunusobod", count: 8 }],
  },
} satisfies Schemas["LandingLiveResource"];

const pin = {
  ...listing,
  x: 45,
  y: 40,
  floor: null,
  floors_total: null,
  point: null,
  photo_url: "https://media.example.test/photo.webp",
  age_min: 15,
  is_owner: null,
  in_all: true,
  in_rooms: false,
};

export const pins = {
  generated_at: generatedAt,
  bargains_week: 14,
  pins: [
    pin,
    { ...pin, number: 125002, district: { code: "fixture_unknown", name: "District from the API" } },
  ],
  medians: [
    { district_code: "chilanzar", rooms: 3, median_usd: 800, n: 16 },
    { district_code: "pt:minor", rooms: 3, median_usd: 810, n: 11 },
    { district_code: "fixture_unknown", rooms: 3, median_usd: 620, n: 7 },
  ],
} satisfies Schemas["LandingPinsResource"];
