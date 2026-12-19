import { getLandingMessages } from "@homi/i18n";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { afterEach, beforeEach, expect, it, vi } from "vitest";

import type { LiveSnapshot } from "../components/landing/HeroCount";
import { PhoneLock } from "../components/landing/phone/PhoneLock";
import { Story } from "../components/landing/story/Story";
import { phoneMessages } from "../lib/landing/phoneMessages";
import { live } from "./fixtures/landing-data";

const messages = getLandingMessages("en");
const snapshot: LiveSnapshot = { source: "legacy", data: { ...live, latest: [], showcase: { rent: [], sale: [] } } };
const pin = {
  rooms: 2, delta_pct: -12, area: 60, floor: 3, floors_total: 9, district: { code: "chilonzor", name: "Chilanzar" }, point: null,
  photo_url: null, age_min: 20, is_owner: null, in_all: true, in_rooms: true,
};
const pins = { source: "legacy", pins: [
  { ...pin, number: 1, x: 43.5, y: 55, price_usd: 700, tone: "good" },
  { ...pin, number: 2, x: 10, y: 10, price_usd: 820, tone: null, rooms: 3, age_min: 5 },
] };
const sale = { source: "legacy", pins: [{ ...pin, number: 3, x: 50, y: 50, price_usd: 64_000, tone: "same" }] };

beforeEach(() => {
  vi.stubGlobal("fetch", vi.fn(async (url: string) => Response.json(url.includes("deal=sale") ? sale : pins)));
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

const step = (name: string) => screen.getByRole("button", { name: new RegExp(`^${name} ?[A-Z]`) });

function renderStory(data: LiveSnapshot = snapshot) {
  return render(
    <NextIntlClientProvider locale="en" messages={messages} timeZone="UTC">
      <Story locale="en" botUsername="homi_ci_bot" live={data} />
    </NextIntlClientProvider>,
  );
}

it("shows a step's screen on the phone when the step is chosen", () => {
  const { container } = renderStory();
  const sheet = container.querySelector(".phone-sheet")!;
  const chosen = () => [...sheet.querySelectorAll('[aria-pressed="true"]')].map((chip) => chip.textContent);

  expect(step("Feed").getAttribute("aria-current")).toBe("step");
  expect(sheet.hasAttribute("data-open")).toBe(false);

  fireEvent.click(step("Filters"));
  expect(step("Filters").getAttribute("aria-current")).toBe("step");
  expect(step("Feed").hasAttribute("aria-current")).toBe(false);
  expect(sheet.hasAttribute("data-open")).toBe(true);
  expect(chosen()).toEqual(["Rent", "2", "Chilanzar", "Mirabad", "No agents"]);
  expect(sheet.textContent).toContain("Show 300");
  expect(sheet.textContent).toContain("≈12 a day");

  fireEvent.click(step("Map"));
  expect(sheet.hasAttribute("data-open")).toBe(false);
  expect(container.querySelector(".phone-map")!.hasAttribute("data-shown")).toBe(true);
  expect(container.querySelector(".steps-try")!.hasAttribute("data-shown")).toBe(true);
});

it("is a picture that takes no focus while the show plays", () => {
  const { container } = renderStory();
  const phone = screen.getByRole("img", { name: messages.phone.aria });
  expect(phone.querySelector(".phone-screen")!.hasAttribute("inert")).toBe(true);
  expect(container.querySelector(".phone-feed .phone-price")!.textContent).toContain("$550");
  fireEvent.click(step("Map"));
  expect(screen.getByRole("group", { name: messages.phone.aria })).toBe(phone);
  expect(phone.querySelector(".phone-screen")!.hasAttribute("inert")).toBe(false);
});

/** The live phone with its pins on the map. */
async function renderLive() {
  vi.useFakeTimers();
  const { container } = renderStory();
  // A step chosen before the static version's first frame must survive that frame.
  fireEvent.click(step("Map"));
  await act(() => vi.advanceTimersByTimeAsync(600));
  vi.useRealTimers();
  const phone = screen.getByRole("group", { name: messages.phone.aria });
  expect(phone.querySelector(".phone-map")!.hasAttribute("data-shown")).toBe(true);
  const layer = (selector: string) => phone.querySelector<HTMLElement>(selector)!;
  // jsdom's role queries include controls behind an inert layer.
  function active(selector: string) {
    const element = layer(selector);
    expect(element.closest("[inert]")).toBeNull();
    return element;
  }
  const sheet = layer(".phone-sheet");
  const search = layer(".phone-search");
  const tabs = layer(".phone-tabs");
  const tap = (selector: string, name: string | RegExp) =>
    fireEvent.click(within(active(selector)).getByRole("button", { name }));
  return {
    container,
    sheet,
    search,
    tabs,
    labels: () => {
      expect(layer(".phone-feed").hasAttribute("inert")).toBe(true);
      return [...active(".phone-map").querySelectorAll(".phone-pin")].map((each) => each.textContent);
    },
    card: () => layer(".phone-map-card"),
    prices: () => {
      expect(layer(".phone-map").hasAttribute("inert")).toBe(true);
      return [...active(".phone-feed").querySelectorAll(".phone-price")].map((each) => each.firstChild!.textContent);
    },
    tabScreen: () => {
      expect(search.hasAttribute("inert")).toBe(true);
      expect(sheet.hasAttribute("inert")).toBe(true);
      return within(active(".phone-tab-screen"));
    },
    tab: (name: string) => tap(".phone-tabs", name),
    tapSearch: (name: string | RegExp) => tap(".phone-search", name),
    tapPin: (name: string) => tap(".phone-map-plane", name),
  };
}

it("shows the card of a tapped price and opens the listing in the Mini App", async () => {
  const { card, tab, tabScreen, tapPin } = await renderLive();
  // The example has no listing: its card leads to the bot (BR-LND-017).
  expect(within(card()).getByRole("link").getAttribute("href")).toMatch(/^https:\/\/t\.me\/homi_ci_bot\?start=s_web/);

  tapPin("$820");
  expect(card().closest("[inert]")).toBeNull();
  const link = within(card()).getByRole("link");
  expect(link.textContent).toContain("$820");
  expect(link.getAttribute("href")).toBe("https://t.me/homi_ci_bot?startapp=l_2-web");
  expect(link).toMatchObject({ target: "_blank", rel: "noopener" });

  link.addEventListener("click", (event) => event.preventDefault());
  fireEvent.click(link);
  tab("Saved");
  const saved = tabScreen();
  fireEvent.click(saved.getByRole("button", { name: "Viewed" }));
  expect(saved.getAllByRole("link")).toHaveLength(1);
  expect(saved.getByRole("link").textContent).toContain("$820");
});

it("closes the card with a click between the prices, but not with a drag", async () => {
  const { container, card } = await renderLive();
  const plane = container.querySelector<HTMLElement>(".phone-map-plane")!;
  const pointer = (type: "pointerDown" | "pointerMove" | "pointerUp", clientX: number) =>
    fireEvent[type](plane, { pointerId: 1, isPrimary: true, button: 0, clientX, clientY: 0 });
  pointer("pointerDown", 0);
  pointer("pointerMove", 30);
  pointer("pointerUp", 30);
  fireEvent.click(plane);
  expect(card().hasAttribute("data-open")).toBe(true);

  pointer("pointerDown", 0);
  pointer("pointerMove", 3);
  pointer("pointerUp", 3);
  fireEvent.click(plane);
  expect(card().hasAttribute("data-open")).toBe(false);
});

it("filters the map and the list, and changes the deal", async () => {
  const { labels, search, sheet, tabs, prices, tapSearch } = await renderLive();
  expect(labels()).toEqual(["$550", "$820"]);

  const opener = within(search).getByRole("button", { name: "Filters" });
  fireEvent.click(opener);
  expect(search.hasAttribute("inert")).toBe(true);
  expect(tabs.hasAttribute("inert")).toBe(true);
  expect(sheet.hasAttribute("inert")).toBe(false);
  expect(document.activeElement).toBe(screen.getByRole("dialog", { name: "Filters" }));
  const choices = within(sheet);
  fireEvent.click(choices.getByRole("button", { name: "3" }));
  expect(choices.queryByText(/^Show \d/)).toBeNull();
  fireEvent.keyDown(document.activeElement!, { key: "Escape" });
  expect(sheet.hasAttribute("inert")).toBe(true);
  expect(sheet.hasAttribute("data-open")).toBe(false);
  expect(tabs.hasAttribute("inert")).toBe(false);
  expect(document.activeElement).toBe(opener);
  expect(labels()).toEqual(["$820"]);

  tapSearch(/^3.room$/);
  expect(sheet.hasAttribute("inert")).toBe(false);
  fireEvent.click(choices.getByRole("button", { name: "Reset" }));
  fireEvent.click(choices.getByRole("button", { name: "Show 4,100" }));
  expect(sheet.hasAttribute("inert")).toBe(true);
  tapSearch("List");
  // The examples give way to the listings, the freshest first.
  expect(prices()).toEqual(["$820", "$700"]);

  tapSearch("Buy");
  await waitFor(() => expect(prices()).toEqual(["$64,000"]));
  expect(fetch).toHaveBeenLastCalledWith("/api/pins/?deal=sale&locale=en", expect.anything());
  // Switching deals in the list reuses the sale pins preloaded on entry to the map.
  expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toEqual([
    "/api/pins/?deal=rent&locale=en",
    "/api/pins/?deal=sale&locale=en",
  ]);
});

it("keeps favourites on the page and leads from the radar to its feed", async () => {
  const { card, prices, tab, tabScreen } = await renderLive();
  tab("Saved");
  expect(tabScreen().getByText("Nothing here yet")).toBeTruthy();
  tab("Search");
  expect(card().closest("[inert]")).toBeNull();
  fireEvent.click(within(card()).getByRole("button", { name: "Save", pressed: false }));
  tab("Saved");
  expect(tabScreen().getByRole("link").textContent).toContain("$550");

  tab("Radar");
  const radar = tabScreen();
  expect(radar.getByText(/≈12 a day/)).toBeTruthy();
  fireEvent.click(radar.getByRole("switch", { checked: true }));
  expect(radar.getByText("Paused")).toBeTruthy();
  expect(radar.getByRole("link", { name: /New radar/ }).getAttribute("href")).toContain("homi_ci_bot?start=s_web");
  fireEvent.click(radar.getByRole("button", { name: /Chilanzar · Mirabad/ }));
  expect(prices()).toEqual(["$700"]);
});

it("shows no number in the sheet without live data", () => {
  const { container } = renderStory(null);
  fireEvent.click(step("Filters"));
  expect(container.querySelector(".phone-sheet .phone-button")!.textContent).toBe("Show");
  expect(container.querySelector(".phone-lock-counter")).toBeNull();
});

it("asks for the map and the pins after the page has loaded, and keeps the example flat's place free", async () => {
  vi.useFakeTimers();
  const { container } = renderStory();
  const labels = () => [...container.querySelectorAll(".phone-pin")].map((pin) => pin.textContent);
  await act(() => vi.advanceTimersByTimeAsync(599));
  expect(fetch).not.toHaveBeenCalled();
  expect(container.querySelector(".phone-map-plane img")).toBeNull();

  await act(() => vi.advanceTimersByTimeAsync(1));
  expect(fetch).toHaveBeenCalledExactlyOnceWith("/api/pins/?deal=rent&locale=en", expect.anything());
  expect(container.querySelector(".phone-map-plane img")).not.toBeNull();
  expect(labels()).toEqual(["$550", "$820"]);
});

it("keeps the example flat on the map when the pins do not come", async () => {
  vi.mocked(fetch).mockResolvedValue(Response.json({ error: "unavailable" }, { status: 503 }));
  const { container } = renderStory();
  await waitFor(() => expect(fetch).toHaveBeenCalled(), { timeout: 2000 });
  expect([...container.querySelectorAll(".phone-pin")].map((pin) => pin.textContent)).toEqual(["$550"]);
});

const push = { number: 1, rooms: 2, price_usd: 600, delta_pct: -12, tone: "good", district: "Chilanzar", seen_at: "2026-12-15T08:40:00Z" };

function renderLock(latest: typeof push[], shown: number | null) {
  const lock = { source: "legacy", now: "2026-12-15T09:00:00Z", latest, sheet: null, counter: "110 new apartments" } as const;
  const { container } = render(
    <NextIntlClientProvider locale="en" messages={phoneMessages("en")} timeZone="UTC">
      <PhoneLock
        locale="en"
        words={(key, values = {}) => [key, ...Object.values(values)].join(" ")}
        live={lock}
        shown={shown}
      />
    </NextIntlClientProvider>,
  );
  return { container, pushes: [...container.querySelectorAll<HTMLElement>(".phone-push")] };
}

it("drops the oldest push first and tells ages by the snapshot's clock", () => {
  const older = { ...push, number: 2, rooms: 5, tone: "same", seen_at: "2026-12-15T07:30:00Z" };
  const first = renderLock([push, older], 1);
  expect(first.pushes.map((item) => within(item).getByText(/roomsShort/).textContent)).toEqual(["roomsShort 5 · Chilanzar"]);
  expect(first.pushes[0].textContent).toContain("ageHour 1");
  // `same` is no news on a push (BR-LND-012).
  expect(first.pushes[0].querySelector(".phone-mark")).toBeNull();
  cleanup();

  const both = renderLock([push, older], 2).pushes;
  expect(both).toHaveLength(2);
  expect(both[1].textContent).toContain("ageMinute 20");
  expect(both[1].querySelector(".phone-mark")!.textContent).toBe("marketDelta −12%");
});

it("shows Tashkent time, and the example flat where there is no data", () => {
  vi.useFakeTimers({ now: new Date("2026-12-15T20:05:00Z") });
  const { container, pushes } = renderLock([], 4);
  expect(container.querySelector(".phone-lock-clock")!.textContent).toBe("01:05");
  expect(container.querySelector(".phone-lock-date")!.textContent).toBe("Wednesday 16 December");
  expect(pushes).toHaveLength(1);
  expect(pushes[0].textContent).toContain("Chilanzar");
});

it("is dark while the phone is unlocked", () => {
  const { container, pushes } = renderLock([push], null);
  expect(pushes).toHaveLength(0);
  expect(container.querySelector(".phone-lock")!.hasAttribute("data-shown")).toBe(false);
});
