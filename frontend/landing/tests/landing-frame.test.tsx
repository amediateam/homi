import { getLandingMessages } from "@homi/i18n";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { afterEach, expect, it, vi } from "vitest";

import { FloatingQr } from "../components/landing/FloatingQr";
import { HeroCount, type LiveSnapshot } from "../components/landing/HeroCount";
import { LandingFrame } from "../components/landing/LandingFrame";
import { LangHint, languageBootScript } from "../components/landing/LangHint";
import { LanguageMenu } from "../components/landing/LanguageMenu";
import { getLandingBrand } from "../lib/brand";
import { getLive } from "../lib/landing-data";
import { live } from "./fixtures/landing-data";

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
});

const names = { ru: "Русский", uz: "Oʻzbekcha", en: "English" };

it("opens the language menu by keyboard, moves focus and restores it on Escape", () => {
  render(<LanguageMenu page="home" locale="ru" names={names} label="Язык" />);
  const trigger = screen.getByRole("button", { name: "RU — Язык: Русский" });
  expect(trigger.getAttribute("aria-expanded")).toBe("false");
  expect(trigger.getAttribute("aria-haspopup")).toBe("menu");
  trigger.focus();

  fireEvent.keyDown(trigger, { key: "ArrowDown" });
  expect(trigger.getAttribute("aria-expanded")).toBe("true");
  const menu = screen.getByRole("menu", { name: "Язык" });
  const items = within(menu).getAllByRole("menuitemradio");
  expect(items.map((item) => item.getAttribute("aria-checked"))).toEqual(["true", "false", "false"]);
  expect(document.activeElement).toBe(items[0]);
  fireEvent.keyDown(items[0], { key: "ArrowUp" });
  expect(document.activeElement).toBe(items[2]);
  fireEvent.keyDown(items[2], { key: "Home" });
  expect(document.activeElement).toBe(items[0]);
  fireEvent.keyDown(items[0], { key: "Escape" });
  expect(document.activeElement).toBe(trigger);
  expect(trigger.getAttribute("aria-expanded")).toBe("false");

  fireEvent.click(trigger);
  expect(screen.getByRole("menu")).toBe(menu);
  fireEvent.pointerDown(document.body);
  expect(screen.queryByRole("menu")).toBeNull();
});

it("unhides and updates the hint links from the parser-time script", () => {
  const { container } = render(<LangHint />);
  expect(within(container).queryAllByRole("link")).toEqual([]);

  const place = { pathname: "/", search: "?lang=xx&s=Campaign", hash: "#main", replace: vi.fn() };
  const storage = { getItem: () => null };
  const boot = new Function("location", "localStorage", "navigator", "document", languageBootScript);
  boot(place, storage, { languages: ["en-GB"] }, document);

  expect(place.replace).not.toHaveBeenCalled();
  expect(screen.getByRole("link", { name: "Oʻzbek tilida ochish" }).getAttribute("href")).toMatch(/\/uz\/\?s=Campaign#main$/);
  expect(screen.getByRole("link", { name: "Open in English" }).getAttribute("lang")).toBe("en");
});

it("redirects the Russian privacy page to the stored language without a hint or a redirect loop", () => {
  const place = { pathname: "/privacy/", search: "?s=web", hash: "#main", replace: vi.fn() };
  const boot = new Function("location", "localStorage", "navigator", "document", "window", languageBootScript);
  const run = () => boot(place, { getItem: () => "uz" }, { languages: ["en"] },
    document.implementation.createHTMLDocument(), { addEventListener: vi.fn(), setTimeout: vi.fn() });
  run();
  expect(place.replace).toHaveBeenCalledWith("/uz/privacy/?s=web#main");
  place.search = "?lang=ru";
  run();
  place.pathname = "/en/privacy/";
  place.search = "";
  run();
  expect(place.replace).toHaveBeenCalledTimes(1);
});

it.each(["persisted pageshow", "three-second timeout"])("restores the redirecting document on %s", (trigger) => {
  vi.useFakeTimers();
  const pageDocument = document.implementation.createHTMLDocument();
  const pageWindow = Object.assign(new EventTarget(), { setTimeout });
  const style = pageDocument.documentElement.style;
  const place = {
    pathname: "/", search: "?lang=xx&s=Campaign", hash: "#main",
    replace: vi.fn(() => { expect(style.visibility).toBe("hidden"); }),
  };
  const boot = new Function("location", "localStorage", "navigator", "document", "window", languageBootScript);
  boot(place, { getItem: () => "en" }, { languages: ["ru"] }, pageDocument, pageWindow);
  expect(place.replace).toHaveBeenCalledWith("/en/?s=Campaign#main");

  pageWindow.dispatchEvent(new PageTransitionEvent("pageshow", { persisted: false }));
  vi.advanceTimersByTime(2999);
  expect(style.visibility).toBe("hidden");

  if (trigger === "persisted pageshow") {
    pageWindow.dispatchEvent(new PageTransitionEvent("pageshow", { persisted: true }));
  } else {
    vi.advanceTimersByTime(1);
  }
  expect(style.visibility).toBe("");
});

it("shows the floating QR only after the hero and keeps it dismissed on scroll", () => {
  const observers = new Map<string, IntersectionObserverCallback>();

  vi.stubGlobal("IntersectionObserver", class {
    constructor(private readonly callback: IntersectionObserverCallback) {}

    observe(element: Element) {
      observers.set(element.id, this.callback);
    }

    disconnect() {}
  });

  function report(id: string, visible: boolean, ratio: number) {
    act(() => {
      observers.get(id)?.([{
        isIntersecting: visible,
        intersectionRatio: ratio,
        boundingClientRect: { bottom: -1 },
      } as IntersectionObserverEntry], {} as IntersectionObserver);
    });
  }

  render(
    <>
      <div id="landing-story" />
      <div id="landing-final" />
      <FloatingQr qr={{ src: "/img/qr-placeholder.svg", href: "https://t.me/homi_ci_bot" }}
        label="QR code: open HOMI on your phone" title="On your phone" closeLabel="Hide QR code" />
    </>,
  );
  expect(screen.queryByRole("complementary")).toBeNull();
  report("landing-story", false, 0);
  const panel = screen.getByRole("complementary", { name: "QR code: open HOMI on your phone" });
  expect(within(panel).getByRole("link").getAttribute("href")).toBe("https://t.me/homi_ci_bot");

  report("landing-final", true, 0.5);
  expect(screen.queryByRole("complementary")).toBeNull();
  report("landing-final", false, 0);
  const close = screen.getByRole("button", { name: "Hide QR code" });
  expect(close.tagName).toBe("BUTTON");
  close.focus();
  expect(document.activeElement).toBe(close);
  fireEvent.click(close);
  report("landing-final", true, 0.8);
  report("landing-final", false, 0);
  expect(screen.queryByRole("complementary")).toBeNull();
});

it("uses the weekly count when the day is too small and hides counts without data", () => {
  const messages = getLandingMessages("en");
  const snapshot = (day: number, week: number): LiveSnapshot => ({
    source: "stub",
    data: { ...live, day, week, latest: [], showcase: { rent: [], sale: [] } },
  });
  const element = (value: LiveSnapshot) => (
    <NextIntlClientProvider locale="en" messages={messages}>
      <HeroCount locale="en" live={value} />
    </NextIntlClientProvider>
  );
  const { container, rerender } = render(element(snapshot(99, 101)));
  expect(container.querySelector("[data-live-count]")?.textContent).toBe("101");
  expect(container.textContent).toContain(messages.count.week);
  expect(screen.getByText(messages.demo.label)).toBeTruthy();

  rerender(element(snapshot(99, 99)));
  expect(container.querySelector("[data-live-count]")).toBeNull();
  expect(screen.queryByText(messages.demo.label)).toBeNull();
  rerender(element(null));
  expect(container.textContent).toBe(messages.final.free);
});

const homeMessages = getLandingMessages("en");

function renderHome(snapshot: LiveSnapshot, ownerEnabled = false) {
  vi.stubEnv("NEXT_PUBLIC_SITE_URL", undefined);
  vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", "homi_ci_bot");
  vi.stubEnv("NEXT_PUBLIC_SUPPORT_USERNAME", undefined);
  const qr = { src: "/img/qr-placeholder.svg", href: "https://t.me/homi_ci_bot" };
  const labels = {
    qrAside: homeMessages.qr.aside, qrTitle: homeMessages.qr.title,
    qrClose: homeMessages.qr.close, cta: homeMessages.cta,
  };
  return render(
    <NextIntlClientProvider locale="en" messages={homeMessages} timeZone="UTC">
      <LandingFrame locale="en" site={getLandingBrand()} live={snapshot} rentPins={null} showcase={null} qr={qr} labels={labels} ownerEnabled={ownerEnabled} />
    </NextIntlClientProvider>,
  );
}

it.each([true, false])("gates all three server-rendered owner links together (enabled: %s)", (enabled) => {
  const { container } = renderHome(null, enabled);
  expect(container.querySelectorAll('a[href="/en/list-your-apartment/"]')).toHaveLength(enabled ? 3 : 0);
  expect(container.querySelector('footer a[href="/en/privacy/"]')).toBeTruthy();
  expect(container.querySelector('header [aria-current="page"]')?.getAttribute("href"))
    .toBe(enabled ? "/en/" : undefined);
});

it.each([["legacy", 0], ["native", 0], ["stub", 5]] as const)(
  "renders the home counters and %s data with %d demo markers (counters, lock screens and showcase)",
  (source, markers) => {
    const { container } = renderHome({ source, data: { ...live, latest: [], showcase: { rent: [], sale: [] } } });
    expect([...container.querySelectorAll("[data-live-count]")].map((count) => count.textContent)).toEqual(["110", "110"]);
    expect(container.querySelector("#live-count b")?.textContent).toBe("110");
    expect(container.querySelectorAll("[data-demo-marker]")).toHaveLength(markers);
  },
);

it.each([false, true])("mounts the owners block only while the owner cabinet is on (%s)", (enabled) => {
  const { container } = renderHome(null, enabled);
  const href = "/en/list-your-apartment/";
  const owners = screen.queryByRole("region", { name: homeMessages.own.h2 });
  if (!enabled) {
    expect(owners).toBeNull();
    expect(container.querySelector("[data-owner-link]")).toBeNull();
    return;
  }
  expect(within(owners!).getByRole("link", { name: homeMessages.own.cta }).getAttribute("href")).toBe(href);
  expect(owners!.previousElementSibling?.classList.contains("comparison")).toBe(true);
  expect(owners!.nextElementSibling?.classList.contains("savings")).toBe(true);
});

it("renders the home without either counter when live data is null", () => {
  const { container } = renderHome(null);
  expect(screen.getByRole("heading", { name: homeMessages.hero.kicker })).toBeTruthy();
  expect(screen.getByRole("heading", { name: homeMessages.final.h2 })).toBeTruthy();
  expect(container.querySelectorAll("[data-live-count], [data-demo-marker]")).toHaveLength(0);
});

it("renders the home without live numbers after the loader gets a 503", async () => {
  vi.stubEnv("API_URL", "https://api.example.test/api/v1");
  const fetch = vi.fn<typeof globalThis.fetch>().mockResolvedValue(new Response(null, { status: 503 }));
  vi.stubGlobal("fetch", fetch);

  const snapshot = await getLive("en");
  expect(fetch).toHaveBeenCalledWith(new URL("https://api.example.test/api/v1/landing/live"), expect.anything());
  expect(snapshot).toBeNull();
  const { container } = renderHome(snapshot);
  expect(screen.getByRole("heading", { name: homeMessages.hero.kicker })).toBeTruthy();
  expect(screen.getByRole("heading", { name: homeMessages.final.h2 })).toBeTruthy();
  expect(container.querySelectorAll("[data-live-count], [data-demo-marker]")).toHaveLength(0);
});
