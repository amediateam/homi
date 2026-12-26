import { getLandingMessages } from "@homi/i18n";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, expect, it, vi } from "vitest";

import type { LiveSnapshot } from "../components/landing/HeroCount";
import { Showcase } from "../components/landing/showcase/Showcase";
import { tashkentDistricts } from "../lib/landing/districts";
import type { ShowcaseRows } from "../lib/landing/showcase";
import { live } from "./fixtures/landing-data";

const site = { name: "Test Homes", botUsername: "homi_ci_bot" };
const messages = getLandingMessages("ru");
const snapshot: LiveSnapshot = {
  source: "stub", data: {
    ...live, day: 99, week: 1201, latest: [],
    showcase: { rent: [{ district_code: "chilonzor", count: 22 }], sale: [{ district_code: "yunusobod", count: 8 }] },
  },
};
const card = {
  number: 47, tag: "Хозяин", photo: "https://media.example.test/photo.jpg",
  price: "$750", period: "/мес", facts: "3‑комн.", place: "Чиланзар", age: "15 мин назад",
};
const rent: ShowcaseRows = { source: "legacy", cards: [card] };
const sale: ShowcaseRows = { source: "stub", cards: [{ ...card, number: 48, price: "$80 000", period: "" }] };
const base = `https://t.me/${site.botUsername}?startapp=`;
const button = (name: string) => screen.getByRole("button", { name });
const search = () => screen.getByRole("link", { name: "Найти" });
const districts = () => within(screen.getByRole("navigation", { name: "Районы Ташкента" })).getAllByRole("link");

function block(data: LiveSnapshot = snapshot, rows: ShowcaseRows | null = rent) {
  return (
    <NextIntlClientProvider locale="ru" messages={messages} timeZone="Asia/Tashkent">
      <Showcase locale="ru" site={site} live={data} rent={rows} />
    </NextIntlClientProvider>
  );
}

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  history.replaceState(null, "", "/");
});

it("puts the brand, weekly lead, real GET form, card and counts in the server HTML", () => {
  const dom = new DOMParser().parseFromString(renderToStaticMarkup(block()), "text/html");
  const about = dom.querySelector(".showcase-about")!;
  expect(about.querySelector("b")?.textContent).toBe(site.name);
  expect(about.textContent).toContain(`@${site.botUsername}`);
  expect(about.querySelector("a")).toBeNull();
  expect(about.nextElementSibling?.textContent).toBe(messages.vit.h2);
  expect(dom.querySelector(".showcase-lead")?.textContent).toContain("1 201 новая квартира за неделю");
  expect(dom.querySelector("form[method=get][action='/api/showcase/'] button[type=submit]")).not.toBeNull();
  expect(dom.querySelector(".showcase-row a")?.getAttribute("href")).toBe(base + "l_47-web");
  expect(dom.querySelector("nav small")?.textContent).toBe("22 квартиры");
  expect(dom.querySelectorAll("[data-demo-marker]")).toHaveLength(1);
});

it("lists the district outside the fixed twelve only while listings are counted there", () => {
  const rows = [{ district_code: "yangi_toshkent" as const, count: 3 }];
  render(block({ ...snapshot, data: { ...snapshot.data, showcase: { rent: rows, sale: [] } } } as LiveSnapshot));
  expect(districts()).toHaveLength(13);
  expect(districts()[12].textContent).toContain("Янги Ташкент");
  expect(districts()[12].textContent).toContain("3 квартиры");
  expect(districts()[12].getAttribute("href")).toContain("dyangi_toshkent");
});

it("keeps all the district targets, a plain lead and an editable search without either snapshot", () => {
  const { container } = render(block(null, null));
  expect(screen.getByText(messages.vit.lead._.replaceAll("\u00a0", " "))).toBeTruthy();
  expect(container.querySelector(".showcase-row, nav small, [data-demo-marker]")).toBeNull();
  expect(districts().map((a) => a.getAttribute("href"))).toEqual(
    tashkentDistricts.map((code) => base + `f_rent-ctashkent-d${code}-web`),
  );
  expect(search().getAttribute("href")).toBe(base + "f_rent-ctashkent-web");
  expect(screen.getAllByRole("combobox")[0].querySelectorAll("option")).toHaveLength(13);
});

it("marks counts from a stub even when the totals are too small for a lead and there are no rent photos", () => {
  const { container } = render(block({ ...snapshot, data: { ...snapshot.data, week: 99 } }, { source: "stub", cards: [] }));
  expect(container.querySelector(".showcase-lead")?.textContent).toBe(messages.vit.lead._);
  expect(container.querySelector(".showcase-cards")).toBeNull();
  expect(container.querySelector("nav [data-demo-marker]")).not.toBeNull();
  expect(districts()[1].textContent).toContain("22 квартиры");
});

it("resets only the budget, uses the WP-62 links and keeps a late sale answer until Buy is chosen again", async () => {
  const pending = Promise.withResolvers<Response>();
  const fetch = vi.fn().mockReturnValue(pending.promise);
  vi.stubGlobal("fetch", fetch);
  const { container } = render(block());
  expect(button("Снять").getAttribute("aria-pressed")).toBe("true");
  expect(screen.getByRole("link", { name: /Свежая аренда/ }).getAttribute("href")).toBe(base + "f_rent-ctashkent-web");
  expect(fetch).not.toHaveBeenCalled();
  const [where, rooms, budget] = screen.getAllByRole("combobox") as HTMLSelectElement[];
  fireEvent.change(where, { target: { value: "yunusobod" } });
  fireEvent.change(rooms, { target: { value: "2" } });
  fireEvent.change(budget, { target: { value: "700" } });
  fireEvent.click(screen.getByRole("switch"));
  expect(search().getAttribute("href")).toBe(base + "f_rent-ctashkent-dyunusobod-r2-m700-o-web");

  fireEvent.click(button("Купить"));
  expect(button("Купить").getAttribute("aria-pressed")).toBe("true");
  expect(button("Снять").getAttribute("aria-pressed")).toBe("false");
  expect(fetch).toHaveBeenCalledWith("/api/pins/?deal=sale&locale=ru&view=showcase", expect.anything());
  expect(container.querySelector(".showcase-row")).toBeNull();
  expect(districts()[0].textContent).toContain("8 квартир");
  expect(districts()[1].querySelector("small")).toBeNull();
  expect(districts()[2].getAttribute("href")).toBe(base + "f_sale-ctashkent-dmirzo_ulugbek-web");
  expect(budget.value).toBe("");
  expect([...budget.options].map((option) => option.value)).toEqual(["", "50000", "80000", "100000", "150000", "250000"]);
  fireEvent.change(budget, { target: { value: "100000" } });
  expect(search().getAttribute("href")).toBe(base + "f_sale-ctashkent-dyunusobod-r2-m100000-o-web");

  fireEvent.click(button("Снять"));
  await act(async () => pending.resolve(Response.json(sale)));
  expect(container.querySelector(".showcase-row a")?.getAttribute("href")).toBe(base + "l_47-web");
  expect(budget.value).toBe("");
  fireEvent.click(button("Купить"));
  await waitFor(() => expect(container.querySelector(".showcase-row a")?.getAttribute("href")).toBe(base + "l_48-web"));
  expect(container.querySelector(".showcase-cards [data-demo-marker]")).not.toBeNull();
  expect(fetch).toHaveBeenCalledTimes(1);
});

it.each(["503", "offline", "empty"])("keeps the form and district links after a %s sale answer", async (failure) => {
  const fetch = vi.fn(async () => {
    if (failure === "offline") throw new Error("Offline");
    return failure === "503" ? new Response(null, { status: 503 }) : Response.json({ source: "stub", cards: [] });
  });
  vi.stubGlobal("fetch", fetch);
  const { container } = render(block(null));
  await act(async () => { fireEvent.click(button("Купить")); });
  fireEvent.click(button("Снять"));
  fireEvent.click(button("Купить"));
  expect(fetch).toHaveBeenCalledTimes(1);
  expect(container.querySelector(".showcase-cards, nav small")).toBeNull();
  expect(districts()).toHaveLength(12);
  expect(search().getAttribute("href")).toBe(base + "f_sale-ctashkent-web");
});

it("hides a failed image, falls back to the bot for an invalid number and updates both scroll limits", () => {
  const { container } = render(block(null, { source: "native", cards: [{ ...card, number: 0 }] }));
  const list = container.querySelector<HTMLElement>(".showcase-row")!;
  expect(list.querySelector("a")?.getAttribute("href")).toMatch(/^https:\/\/t.me\/homi_ci_bot\?start=s_web/);
  const img = list.querySelector("img")!;
  fireEvent.error(img);
  expect(img.hidden).toBe(true);
  const scrollBy = vi.fn();
  Object.defineProperties(list, { clientWidth: { value: 320 }, scrollWidth: { value: 900 }, scrollBy: { value: scrollBy } });
  fireEvent(window, new Event("resize"));
  expect(button("Назад").hasAttribute("disabled")).toBe(true);
  fireEvent.click(button("Дальше"));
  expect(scrollBy).toHaveBeenCalledWith({ left: 320 });
  fireEvent.scroll(list, { target: { scrollLeft: 579.5 } });
  expect(button("Дальше").hasAttribute("disabled")).toBe(true);
  fireEvent.click(button("Назад"));
  expect(scrollBy).toHaveBeenCalledWith({ left: -320 });
});

function phone() {
  const media = Object.assign(new EventTarget(), { matches: true });
  vi.stubGlobal("matchMedia", (query: string) => query === "(max-width: 760px)" ? media : null);
  history.replaceState({ router: "kept" }, "", "/uz/?s=test#vit");
  render(block(null, null));
  const pill = screen.getByRole("button", { name: /Где искать/ });
  const sheet = document.querySelector("dialog")!;
  // jsdom has the element but not its native modal methods. Playwright exercises focus containment and Escape.
  sheet.showModal = () => { sheet.open = true; };
  sheet.close = () => { sheet.open = false; };
  fireEvent.click(pill);
  return { pill, sheet, media };
}

it("adds one history step without changing the address or router data, then restores focus on Back", async () => {
  const back = vi.spyOn(history, "back");
  const { pill, sheet } = phone();
  expect(screen.getByRole("dialog", { name: "Поиск" })).toBe(sheet);
  expect(document.activeElement).toBe(screen.getByRole("search"));
  expect(history.state).toEqual({ router: "kept", showcaseSheet: true });
  expect(location.pathname + location.search + location.hash).toBe("/uz/?s=test#vit");
  history.back();
  await waitFor(() => expect(sheet.open).toBe(false));
  expect(history.state).toEqual({ router: "kept" });
  expect(back).toHaveBeenCalledTimes(1);
  // The pill is focused in the next frame, after the router's own popstate handling.
  await waitFor(() => expect(document.activeElement).toBe(pill));
});

it("reopens the phone sheet on Forward without pushing a second entry", async () => {
  const push = vi.spyOn(history, "pushState");
  const { sheet } = phone();
  history.back();
  await waitFor(() => expect(sheet.open).toBe(false));
  history.forward();
  await waitFor(() => expect(sheet.open).toBe(true));
  expect(history.state).toEqual({ router: "kept", showcaseSheet: true });
  expect(push).toHaveBeenCalledTimes(1);
  expect(document.activeElement).toBe(screen.getByRole("search"));
  history.back();
  await waitFor(() => expect(sheet.open).toBe(false));
  expect(history.state).toEqual({ router: "kept" });
});

it("does not navigate away if another history entry has replaced the sheet's", () => {
  const back = vi.spyOn(history, "back");
  const { pill, sheet } = phone();
  history.replaceState({ router: "new" }, "", "/en/");
  fireEvent.click(button("Закрыть"));
  expect(back).not.toHaveBeenCalled();
  expect(sheet.open).toBe(false);
  expect(document.activeElement).toBe(pill);
  expect(location.pathname).toBe("/en/");
});

it.each(["cross", "cancel", "backdrop", "resize"])("unwinds only the sheet step on %s", async (reason) => {
  const { pill, sheet, media } = phone();
  fireEvent.click(sheet.firstElementChild!);
  expect(sheet.open).toBe(true);
  if (reason === "cross") fireEvent.click(button("Закрыть"));
  if (reason === "cancel") fireEvent(sheet, new Event("cancel", { cancelable: true }));
  if (reason === "backdrop") fireEvent.click(sheet);
  if (reason === "resize") {
    media.matches = false;
    act(() => { media.dispatchEvent(new Event("change")); });
  }
  await waitFor(() => expect(history.state).toEqual({ router: "kept" }));
  expect(sheet.open).toBe(false);
  expect(document.activeElement).toBe(reason === "resize" ? screen.getByRole("search") : pill);
});
