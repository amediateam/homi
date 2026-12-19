import { getLandingMessages } from "@homi/i18n";
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { afterEach, beforeEach, expect, it, vi } from "vitest";

import type { LiveSnapshot } from "../components/landing/HeroCount";
import { PhoneLock } from "../components/landing/phone/PhoneLock";
import { usePins } from "../components/landing/phone/usePins";
import { Story } from "../components/landing/story/Story";
import { devFlags } from "../lib/flags";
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
  delete document.documentElement.dataset.display;
  delete document.documentElement.dataset.simple;
  vi.restoreAllMocks();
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
async function renderLive(data: LiveSnapshot = snapshot) {
  vi.useFakeTimers();
  const { container } = renderStory(data);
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
    tapPin: (price: string) => fireEvent.click(within(active(".phone-map-plane")).getByText(price)),
  };
}

it.each(["static", "v2"])("keeps an early Filters choice and restores its step in %s", async (display) => {
  vi.useFakeTimers();
  document.documentElement.dataset.display = display;
  if (display === "v2") document.documentElement.dataset.simple = "";
  renderStory();
  const opener = step("Filters");
  fireEvent.click(opener);
  await act(() => vi.advanceTimersByTimeAsync(50));
  const dialog = screen.getByRole("dialog", { name: "Filters" });
  expect(document.activeElement).toBe(dialog);
  expect(dialog.closest("[inert]")).toBeNull();
  fireEvent.keyDown(dialog, { key: "Escape" });
  expect(dialog.hasAttribute("inert")).toBe(true);
  expect(document.activeElement).toBe(opener);
});

it("shows the hint only on an uncovered live map, including one opened from Feed", async () => {
  const { container, tab, tapSearch, sheet } = await renderLive();
  const hinted = () => container.querySelector(".steps-try")!.hasAttribute("data-shown");
  for (const other of ["Saved", "Settings", "Radar"]) {
    tab(other);
    expect(hinted()).toBe(false);
    tab("Search");
    expect(hinted()).toBe(true);
  }
  tapSearch("Filters");
  expect(hinted()).toBe(false);
  fireEvent.keyDown(sheet, { key: "Escape" });
  expect(hinted()).toBe(true);
  tapSearch("List");
  expect(hinted()).toBe(false);
  fireEvent.click(step("Feed"));
  tapSearch("Map");
  expect(hinted()).toBe(true);
});

it("keeps named pins in map order, skips the covered feed and returns focus on Escape", async () => {
  const { search, card, tapSearch } = await renderLive();
  const feed = search.querySelector(".phone-feed")!;
  const plane = search.querySelector<HTMLElement>(".phone-map-plane")!;
  const prices = within(plane).getAllByRole("button");
  expect(prices.map((button) => button.tabIndex)).toEqual([0, 0]);
  expect(within(plane).getByRole("button", { name: /^\$820 · 3.room$/ })).toBe(prices[1]);
  expect(feed.hasAttribute("inert")).toBe(true);
  expect(plane.closest("[inert]")).toBeNull();
  fireEvent.click(prices[1], { detail: 0 });
  expect(within(plane).getAllByRole("button")).toEqual(prices);
  expect(document.activeElement).toBe(within(card()).getByRole("link"));
  fireEvent.keyDown(document.activeElement!, { key: "Escape" });
  expect(document.activeElement).toBe(prices[1]);
  expect(card().hasAttribute("inert")).toBe(true);
  tapSearch("List");
  expect(feed.closest("[inert]")).toBeNull();
  expect(plane.closest("[inert]")).not.toBeNull();
});

it("never reinserts a selected in_all-only listing into the three-room map", async () => {
  vi.mocked(fetch).mockResolvedValueOnce(Response.json({
    ...pins, pins: [{ ...pins.pins[1], number: 100014, in_rooms: false }],
  }));
  const { tapPin, tapSearch, sheet, labels, card } = await renderLive();
  tapPin("$820");
  expect(card().textContent).toContain("$820");
  tapSearch("Filters");
  fireEvent.click(within(sheet).getByRole("button", { name: "3" }));
  fireEvent.keyDown(sheet, { key: "Escape" });
  expect(labels()).toEqual([]);
  expect(card().hasAttribute("inert")).toBe(true);
  expect(card().textContent).not.toContain("$820");
});

it("keeps preview rows and location disabled while four rooms includes five", async () => {
  vi.mocked(fetch).mockResolvedValueOnce(Response.json({ ...pins, pins: [{ ...pins.pins[1], rooms: 5 }] }));
  const { search, tapSearch, sheet, labels } = await renderLive();
  const locate = within(search).getByRole("button", { name: "My location" });
  expect(locate).toHaveProperty("disabled", true);
  fireEvent.click(locate);
  expect(labels()).toEqual(["$550", "$820"]);
  tapSearch("Filters");
  const choices = within(sheet);
  for (const name of [/City Tashkent/, /Rental term Long-term/, /Property Apartment/, "Buy", /Centre/, /Near the centre/,
    /Near the metro/, "Family", "Men", "Women", /Not above the market/]) {
    const button = choices.getByRole("button", { name });
    expect(button).toHaveProperty("disabled", true);
    expect(button.title).toBe(messages.phone.displayOnly);
    fireEvent.click(button);
  }
  expect(choices.getByRole("button", { name: "Show 4,100" })).toBeTruthy();
  expect(choices.queryByRole("button", { name: "5+" })).toBeNull();
  fireEvent.click(choices.getByRole("button", { name: "4+" }));
  fireEvent.keyDown(sheet, { key: "Escape" });
  expect(labels()).toEqual(["$820"]);
});

it("keeps a pending preload through List and lock, caches by locale and deal and aborts on unmount", async () => {
  const pending = Promise.withResolvers<Response>();
  vi.mocked(fetch).mockReturnValueOnce(pending.promise);
  type Demand = { locale: "en" | "uz"; deal: "sale" | "rent"; wanted: boolean };
  const initialProps: Demand = { locale: "en", deal: "sale", wanted: true };
  const { result, rerender, unmount } = renderHook(
    ({ locale, deal, wanted }: Demand) => usePins(locale, deal, wanted),
    { initialProps },
  );
  const signal = () => vi.mocked(fetch).mock.calls.at(-1)![1]!.signal!;
  rerender({ ...initialProps, wanted: false });
  expect(signal().aborted).toBe(false);
  rerender(initialProps);
  expect(fetch).toHaveBeenCalledTimes(1);
  await act(async () => pending.resolve(Response.json(sale)));
  expect(result.current.flats[0].number).toBe(3);
  rerender({ ...initialProps, locale: "uz", wanted: false });
  expect(result.current.flats).toEqual([]);
  expect(fetch).toHaveBeenCalledTimes(1);
  await act(async () => rerender({ ...initialProps, locale: "uz" }));
  await act(async () => rerender({ ...initialProps, deal: "rent" }));
  expect(result.current.flats[0].number).toBe(1);
  rerender(initialProps);
  expect(result.current.flats[0].number).toBe(3);
  expect(fetch).toHaveBeenCalledTimes(3);
  vi.mocked(fetch).mockReturnValueOnce(new Promise(() => {}));
  rerender({ ...initialProps, locale: "uz", deal: "rent" });
  expect(signal().aborted).toBe(false);
  unmount();
  expect(signal().aborted).toBe(true);
});

it("remembers a map visit that ends before the pins can load", async () => {
  vi.useFakeTimers();
  const { container } = renderStory();
  fireEvent.click(step("Map"));
  const search = within(container.querySelector<HTMLElement>(".phone-search")!);
  fireEvent.click(search.getByRole("button", { name: "List" }));
  expect(fetch).not.toHaveBeenCalled();
  await act(() => vi.advanceTimersByTimeAsync(600));
  expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toEqual([
    "/api/pins/?deal=rent&locale=en",
    "/api/pins/?deal=sale&locale=en",
  ]);
  fireEvent.click(search.getByRole("button", { name: "Map" }));
  expect(fetch).toHaveBeenCalledTimes(2);
});

it("hides missing and failed real photos and keeps the compact card's priority tag", async () => {
  const listing = { ...pins.pins[1], photo_url: "https://cdn.homi.loc/flat.webp", is_owner: true };
  vi.mocked(fetch).mockResolvedValueOnce(Response.json({ ...pins, pins: [
    { ...listing, tone: "good" }, { ...listing, x: 35, number: 4, price_usd: 950, photo_url: null },
  ] }));
  const { card, tapPin, tapSearch, search } = await renderLive();
  expect(card().querySelector("img")).not.toBeNull();
  tapPin("$820");
  expect(card().querySelector(".phone-tag")?.textContent).toBe(phoneMessages("en").phone.belowMarket);
  const photo = card().querySelector("img")!;
  expect(photo.src).toBe(listing.photo_url);
  fireEvent.error(photo);
  expect(card().querySelector(".phone-photo")).toBeNull();
  tapPin("$950");
  expect(card().querySelector("img")).toBeNull();
  expect(card().querySelector(".phone-tag")?.textContent).toBe(phoneMessages("en").phone.owner);
  tapSearch("List");
  expect(search.querySelectorAll(".phone-feed img")).toHaveLength(1);
});

it("marks stub listings, saved cards, radar photos and counts with their own sources", async () => {
  const photo = "https://cdn.homi.loc/rent.webp";
  vi.mocked(fetch).mockResolvedValueOnce(Response.json({ source: "stub", pins: [
    { ...pins.pins[0], x: 30, photo_url: photo },
    { ...pins.pins[0], number: 8, photo_url: "https://cdn.homi.loc/other.webp", in_rooms: false },
    ...Array.from({ length: 4 }, (_, i) => ({ ...pins.pins[0], number: 9 + i, photo_url: null })),
    { ...pins.pins[0], number: 13, photo_url: "https://cdn.homi.loc/last.webp" },
  ] }));
  const { tapPin, tapSearch, search, sheet, tab, card, container } = await renderLive();
  const marked = (layer: string) => container.querySelector(`${layer} [data-demo-marker]`);
  expect(marked(".phone-map-note")).toBeTruthy();
  tapPin("$700");
  expect(marked(".phone-map-card")).toBeTruthy();
  fireEvent.click(within(card()).getByRole("button", { name: "Save" }));
  const link = within(card()).getByRole("link");
  link.addEventListener("click", (event) => event.preventDefault());
  fireEvent.click(link);
  tapSearch("List");
  expect(marked(".phone-feed")).toBeTruthy();
  tapSearch("Filters");
  expect(marked(".phone-sheet-foot")).toBeNull();
  fireEvent.keyDown(sheet, { key: "Escape" });
  tapSearch("Buy");
  expect(marked(".phone-feed")).toBeNull();
  tab("Saved");
  expect(marked(".phone-tab-screen")).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: "Viewed" }));
  expect(marked(".phone-tab-screen")).toBeTruthy();
  tab("Radar");
  expect(search.hasAttribute("inert")).toBe(true);
  expect([...container.querySelectorAll<HTMLImageElement>(".phone-collage img")].map((img) => img.src))
    .toEqual([photo, "https://cdn.homi.loc/last.webp"]);
  expect(marked(".phone-collage")).toBeTruthy();
  expect(marked(".phone-radar .phone-hint")).toBeNull();
});

it("marks only visible stub forecasts and keeps the legacy weekly text with no example collage", async () => {
  vi.mocked(fetch).mockResolvedValueOnce(Response.json({ ...pins, pins: [pins.pins[1]] }));
  const data = { ...snapshot.data, sheet: { ...live.sheet, demo: { count: 2, per_day: 0.5 } } };
  const { container, tab, tapSearch, sheet } = await renderLive({ source: "stub", data });
  tapSearch("Filters");
  const marker = () => sheet.querySelector(".phone-sheet-foot [data-demo-marker]");
  expect(marker()).toBeTruthy();
  fireEvent.click(within(sheet).getByRole("button", { name: "2" }));
  expect(marker()).toBeNull();
  fireEvent.keyDown(sheet, { key: "Escape" });
  tab("Radar");
  expect(container.querySelector(".phone-collage")).toBeNull();
  const forecast = container.querySelector(".phone-radar .phone-hint")!;
  expect(forecast.firstChild?.textContent).toBe("📡 Radar: 4 a week");
  expect(forecast.querySelector("[data-demo-marker]")).toBeTruthy();
  fireEvent.click(screen.getByRole("switch"));
  expect(forecast.querySelector("[data-demo-marker]")).toBeNull();
});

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

it("checks release distance, ignores foreign pointers and finishes outside before capture", async () => {
  const { container, card } = await renderLive();
  const plane = container.querySelector<HTMLElement>(".phone-map-plane")!;
  const down = { pointerId: 1, button: 0, isPrimary: true, clientX: 10, clientY: 10 };
  fireEvent.pointerDown(plane, down);
  fireEvent.pointerUp(document.body, { ...down, pointerId: 2 });
  fireEvent.pointerCancel(plane, { ...down, pointerId: 2 });
  fireEvent.pointerUp(plane, { ...down, clientX: 13, clientY: 14 });
  fireEvent.click(plane, { detail: 1 });
  expect(card().hasAttribute("data-open")).toBe(true);

  fireEvent.pointerDown(plane, down);
  fireEvent.pointerUp(document.body, down);
  fireEvent.pointerMove(plane, { ...down, clientX: 40 });
  fireEvent.click(plane, { detail: 1 });
  expect(card().hasAttribute("data-open")).toBe(false);
});

function timedMap() {
  vi.useFakeTimers();
  document.documentElement.dataset.display = "v2";
  vi.stubGlobal("IntersectionObserver", class {
    observe() {}
    disconnect() {}
  });
  const { container } = renderStory();
  const screen = container.querySelector<HTMLElement>(".phone-screen")!;
  const plane = container.querySelector<HTMLElement>(".phone-map-plane")!;
  Object.defineProperty(screen, "offsetWidth", { value: 390 });
  vi.spyOn(screen, "getBoundingClientRect").mockReturnValue(new DOMRect(0, 0, 390, 844));
  vi.spyOn(plane, "getBoundingClientRect").mockReturnValue(new DOMRect(0, 0, 1800, 1125));
  Object.defineProperties(plane, {
    offsetParent: { value: plane.parentElement },
    offsetLeft: { value: -588 },
    offsetTop: { value: -369 },
  });
  const example = plane.querySelector<HTMLElement>("[data-tap=example]")!;
  vi.spyOn(example, "getBoundingClientRect").mockReturnValue(new DOMRect(160, 300, 70, 30));
  const replay = () => fireEvent.click(step("Map"));
  replay();
  return {
    plane, replay, screen,
    tap: () => screen.querySelector<HTMLElement>(".phone-tap"),
    advance: (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms)),
  };
}

it("restarts cursor timers on a same-beat replay and fades the dot before removal", async () => {
  const { tap, replay, screen, advance } = timedMap();
  await advance(1000);
  replay();
  await advance(400);
  expect(tap()).toBeNull();
  await advance(950);
  expect(tap()?.style.translate).toBe("195px 315px");
  await advance(620);
  expect(tap()?.hasAttribute("data-down")).toBe(true);
  await advance(130);
  await advance(130);
  expect(tap()?.hasAttribute("data-fading")).toBe(true);
  expect(screen.hasAttribute("inert")).toBe(true);
  await advance(250);
  expect(tap()).toBeNull();
  await advance(1620);
  expect(screen.hasAttribute("inert")).toBe(false);
});

it.each([
  ["-32.5px 9px", -32.5, 9],
  ["none", 0, 0],
] as const)("freezes a demo pan at %s, drags from there and resets on replay", async (painted, x, y) => {
  const { plane, replay, screen, advance, tap } = timedMap();
  await advance(4100);
  expect(screen.hasAttribute("inert")).toBe(false);
  const price = plane.querySelector<HTMLElement>('[data-number="2"]')!;
  vi.spyOn(price, "getBoundingClientRect").mockReturnValue(new DOMRect(120, 400, 60, 30));
  await advance(3050);
  expect(plane.style.transition).toContain("900ms");
  expect(plane.style.translate).toBe("-80px 22px");
  const computed = window.getComputedStyle.bind(window);
  vi.spyOn(window, "getComputedStyle").mockImplementation((node) =>
    node === plane ? { translate: painted } as CSSStyleDeclaration : computed(node));
  const position = () => {
    const [left, top = 0] = plane.style.translate.split(/\s+/).map(parseFloat);
    return [left, top];
  };
  const down = { pointerId: 1, button: 0, isPrimary: true, clientX: 10, clientY: 10 };
  fireEvent.pointerDown(plane, down);
  expect(tap()).toBeNull();
  expect(plane.style.transition).toBe("none");
  expect(position()).toEqual([x, y]);
  fireEvent.pointerMove(plane, { ...down, clientX: 17 });
  expect(position()).toEqual([x + 7, y]);
  replay();
  expect(screen.hasAttribute("inert")).toBe(true);
  expect(plane.style.translate).toBe("");
  expect(plane.style.transition).toBe("");
  fireEvent.pointerMove(plane, { ...down, clientX: 800 });
  expect(plane.style.translate).toBe("");
  await advance(4100);
  fireEvent.pointerDown(plane, down);
  fireEvent.pointerMove(plane, { ...down, clientX: 20, clientY: 15 });
  expect(plane.style.translate).toBe("10px 5px");
  expect(fetch).toHaveBeenCalledTimes(2);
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

it("shows Tashkent time without inventing a push for an empty snapshot", () => {
  vi.useFakeTimers({ now: new Date("2026-12-15T20:05:00Z") });
  const { container, pushes } = renderLock([], 4);
  expect(container.querySelector(".phone-lock-clock")!.textContent).toBe("01:05");
  expect(container.querySelector(".phone-lock-date")!.textContent).toBe("Wednesday 16 December");
  expect(pushes).toHaveLength(0);
});

it.each([
  { data: snapshot, noPlaceholders: false, count: 0 },
  { data: null, noPlaceholders: true, count: 0 },
  { data: null, noPlaceholders: false, count: 1 },
])("shows $count example pushes in v1 for $data with DEV-039=$noPlaceholders", async ({ data, noPlaceholders, count }) => {
  vi.useFakeTimers();
  vi.stubGlobal("matchMedia", () => Object.assign(new EventTarget(), { matches: false }));
  document.documentElement.dataset.display = "v1";
  const previous = devFlags.dev039NoPlaceholderNumbers;
  try {
    Object.assign(devFlags, { dev039NoPlaceholderNumbers: noPlaceholders });
    const { container } = renderStory(data);
    const story = container.querySelector<HTMLElement>("#landing-story")!;
    const bounds = vi.spyOn(story, "getBoundingClientRect").mockReturnValue(new DOMRect(0, -3000, 390, 4000));
    Object.defineProperty(story.querySelector("[data-story-timeline]"), "offsetHeight", { value: 2500 });
    await act(() => vi.advanceTimersByTimeAsync(50));
    expect(story.dataset.step).toBe("lock");
    const lock = story.querySelector(".phone-lock")!;
    expect(lock.querySelectorAll(".phone-push")).toHaveLength(count);
    expect(lock.querySelectorAll("[data-demo-marker]")).toHaveLength(count);
    if (count) expect(lock.textContent).toContain(messages.dist.mirobod);

    // Rewind to 8% of the lock phase, before the first push. Its marker should disappear with it.
    const beforePush = 2500 - window.innerHeight + 250 + (4000 - 2500 - 250) * 0.08;
    bounds.mockReturnValue(new DOMRect(0, -beforePush, 390, 4000));
    fireEvent.scroll(window);
    await act(() => vi.advanceTimersByTimeAsync(50));
    expect(story.dataset.step).toBe("lock");
    expect(lock.querySelector(".phone-push, [data-demo-marker]")).toBeNull();
  } finally {
    Object.assign(devFlags, { dev039NoPlaceholderNumbers: previous });
  }
});

it("is dark while the phone is unlocked", () => {
  const { container, pushes } = renderLock([push], null);
  expect(pushes).toHaveLength(0);
  expect(container.querySelector(".phone-lock")!.hasAttribute("data-shown")).toBe(false);
});
