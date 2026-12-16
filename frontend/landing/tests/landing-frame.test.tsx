import { getLandingMessages } from "@homi/i18n";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { afterEach, expect, it, vi } from "vitest";

import { FloatingQr } from "../components/landing/FloatingQr";
import { HeroCount, type LiveSnapshot } from "../components/landing/HeroCount";
import { LangHint, languageBootScript } from "../components/landing/LangHint";
import { LanguageMenu } from "../components/landing/LanguageMenu";
import { live } from "./fixtures/landing-data";

afterEach(cleanup);

const names = { ru: "Русский", uz: "Oʻzbekcha", en: "English" };

it("opens the language menu by keyboard, moves focus and restores it on Escape", () => {
  render(<LanguageMenu locale="ru" names={names} label="Язык" />);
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
  const storage = { getItem: vi.fn(() => null as string | null) };
  const boot = new Function("location", "localStorage", "navigator", "document", languageBootScript);
  boot(place, storage, { languages: ["en-GB"] }, document);

  expect(place.replace).not.toHaveBeenCalled();
  expect(screen.getByRole("link", { name: "Oʻzbek tilida ochish" }).getAttribute("href")).toMatch(/\/uz\/\?s=Campaign#main$/);
  expect(screen.getByRole("link", { name: "Open in English" }).getAttribute("lang")).toBe("en");

  storage.getItem.mockReturnValue("uz");
  boot(place, storage, { languages: ["en-GB"] }, document);
  expect(place.replace).toHaveBeenCalledWith("/uz/?s=Campaign#main");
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
      <div id="landing-hero-scene" />
      <div id="landing-final" />
      <FloatingQr qr={{ src: "/img/qr-placeholder.svg", href: "https://t.me/homi_ci_bot" }}
        label="QR code: open HOMI on your phone" title="On your phone" closeLabel="Hide QR code" />
    </>,
  );
  expect(screen.queryByRole("complementary")).toBeNull();
  report("landing-hero-scene", false, 0);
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
