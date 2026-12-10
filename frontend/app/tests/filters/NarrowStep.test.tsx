import type { Locale } from "@homi/config";
import { getMessages } from "@homi/i18n";
import { type Deal, defaultFilters, normalizeFilters, type SearchFilters } from "@homi/search";
import { fakeTelegram, type FakeTelegram } from "@homi/testing";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { useState } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const session = vi.hoisted(() => ({ me: { currency: "USD" } as { currency: string } | null }));
vi.mock("@/lib/session/SessionProvider", () => ({ useSession: () => ({ me: session.me }) }));

import { NarrowStep } from "@/features/filters/NarrowStep";
import type { CityStats, Reference } from "@/lib/reference/types";
import { resetReference } from "@/lib/reference/useReference";

import { cityOf, feedReference } from "../helpers/reference";

const TASHKENT = cityOf();
const REFERENCE_PRESETS: Reference["price_presets"] = { rent_long: [400, 600, 800], rent_daily: [30, 50], sale: [50_000, 90_000] };
const CITY_STATS: CityStats = {
  code: "tashkent",
  counts: { rent_long: 120, rent_daily: 4, sale: 80 },
  price_presets: { rent_long: [300, 500] },
  typical_price: { rent_long: 450, rent_daily: 35, sale: 60_000 },
};

/** The drafts the step handed over; the first is the initial one. */
const drafts: SearchFilters[] = [];
const latest = () => drafts[drafts.length - 1];

function Host({ initial, rate, rooms, stats }: { initial: SearchFilters; rate: number; rooms: boolean; stats: CityStats | null }) {
  const [filters, setFilters] = useState(initial);
  return (
    <NarrowStep
      filters={filters}
      update={(patch) => {
        const next = normalizeFilters({ ...filters, ...patch });
        drafts.push(next);
        setFilters(next);
      }}
      stats={stats}
      rooms={rooms}
      rate={rate}
    />
  );
}

interface Setup {
  deal?: Deal;
  initial?: Partial<SearchFilters>;
  rate?: number;
  rooms?: boolean;
  stats?: CityStats | null;
  locale?: Locale;
}

function step({ deal = "rent_long", initial = {}, rate = 20, rooms = true, stats = null, locale = "ru" }: Setup = {}) {
  const filters = normalizeFilters({ ...defaultFilters(deal, "tashkent"), ...initial });
  drafts.splice(0, drafts.length, filters);
  return render(
    <NextIntlClientProvider locale={locale} messages={getMessages(locale)} timeZone="Asia/Tashkent">
      <Host initial={filters} rate={rate} rooms={rooms} stats={stats} />
    </NextIntlClientProvider>,
  );
}

const root = () => document.querySelector<HTMLElement>('[data-slot="narrow-step"]')!;
const subtitle = () => root().querySelector('[data-slot="narrow-sub"]')?.textContent ?? null;
const sections = () => [...root().querySelectorAll("[data-section]")].map((node) => node.getAttribute("data-section"));
const heading = (name: string) => within(root().querySelector<HTMLElement>(`[data-section="${name}"]`)!).getByRole("heading").textContent;
const chips = () => [...root().querySelectorAll("[data-preset]")].map((chip) => chip.textContent);
const pressed = () =>
  [...root().querySelectorAll("[data-preset]")].filter((chip) => chip.getAttribute("aria-pressed") === "true").map((chip) => chip.textContent);

let fake: FakeTelegram | null = null;

beforeEach(() => {
  session.me = { currency: "USD" };
  feedReference({ cities: [TASHKENT], reference: { price_presets: REFERENCE_PRESETS } });
  fake = fakeTelegram({ version: "8.0" });
});

afterEach(() => {
  cleanup();
  resetReference();
  fake?.uninstall();
  fake = null;
});

describe("NarrowStep: the body of «Уточним радар» (SCR-030, BR-APP-130)", () => {
  it("the subtitle, the budget with the «до N» chips only and the rooms, in that order", () => {
    step();

    expect(subtitle()).toBe("≈20 объявлений в день — много. Советуем указать бюджет и комнаты, но можно и без этого");
    expect(sections()).toEqual(["narrow-price", "narrow-rooms"]);
    expect(heading("narrow-price")).toBe("Бюджет в месяц");
    expect(heading("narrow-rooms")).toBe("Комнаты");
    expect(chips()).toEqual(["до $400", "до $600", "до $800"]);
    // No from/to fields: the chips only.
    expect(root().querySelectorAll("input")).toHaveLength(0);
    expect(root().querySelector('[data-section="narrow-rooms"] [data-rooms="any"]')).not.toBeNull();
  });

  it.each([
    ["ru", 1, "≈1 объявление в день — много."],
    ["ru", 3, "≈3 объявления в день — много."],
    ["ru", 20, "≈20 объявлений в день — много."],
    ["ru", 21, "≈21 объявление в день — много."],
    ["en", 1, "≈1 listing a day — that’s a lot."],
    ["en", 20, "≈20 listings a day — that’s a lot."],
    ["uz", 1, "Kuniga ≈1 ta eʼlon — koʻp."],
    ["uz", 20, "Kuniga ≈20 ta eʼlon — koʻp."],
  ] as const)("%s, %s a day: «%s…»", (locale, rate, start) => {
    step({ locale, rate });

    expect(subtitle()?.startsWith(start)).toBe(true);
  });

  it("the subtitle rounds the rate and is hidden below one a day", () => {
    step({ rate: 19.6 });
    expect(subtitle()?.startsWith("≈20 ")).toBe(true);
    cleanup();

    step({ rate: 0.9 });
    expect(subtitle()).toBeNull();
    cleanup();

    step({ rate: 0 });
    expect(subtitle()).toBeNull();
  });

  it.each([
    ["rent_long", "Бюджет в месяц", ["до $400", "до $600", "до $800"]],
    ["rent_daily", "Бюджет за сутки", ["до $30", "до $50"]],
    ["sale", "Бюджет", ["до $50 000", "до $90 000"]],
  ] as const)("%s: «%s» with its presets", (deal, title, labels) => {
    step({ deal });

    expect(heading("narrow-price")).toBe(title);
    expect(chips().map((label) => label?.replace(/ | /g, " "))).toEqual(labels);
  });

  it("the city's presets of GET /cities win over the reference's", () => {
    step({ stats: CITY_STATS });

    expect(chips()).toEqual(["до $300", "до $500"]);
  });

  it("no rooms where the section of the full sheet has none", () => {
    step({ rooms: false });

    expect(sections()).toEqual(["narrow-price"]);
  });

  it("a chip is on as the maximum without a minimum; a tap sets the maximum and clears the minimum; a tap on the chip that is on clears it", () => {
    step({ initial: { price_min: 100, price_max: 800 } });
    expect(pressed()).toEqual([]);

    fireEvent.click(screen.getByRole("button", { name: "до $600" }));
    expect(latest()).toEqual(expect.objectContaining({ price_min: null, price_max: 600 }));
    expect(pressed()).toEqual(["до $600"]);

    fireEvent.click(screen.getByRole("button", { name: "до $400" }));
    expect(latest()).toEqual(expect.objectContaining({ price_min: null, price_max: 400 }));
    expect(pressed()).toEqual(["до $400"]);

    fireEvent.click(screen.getByRole("button", { name: "до $400" }));
    expect(latest()).toEqual(expect.objectContaining({ price_min: null, price_max: null }));
    expect(pressed()).toEqual([]);
  });

  it("the rooms pick through the room buttons of the full sheet", () => {
    step();

    fireEvent.click(within(root().querySelector<HTMLElement>('[data-section="narrow-rooms"]')!).getByRole("button", { name: "2" }));
    expect(latest()).toEqual(expect.objectContaining({ rooms_min: 2, rooms_max: 2 }));
  });
});
