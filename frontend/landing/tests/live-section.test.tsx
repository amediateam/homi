import { getLandingMessages } from "@homi/i18n";
import { act, cleanup, render } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, expect, it, vi } from "vitest";

import type { LiveSnapshot } from "../components/landing/HeroCount";
import { LiveSection } from "../components/landing/LiveSection";
import { devFlags } from "../lib/flags";
import { live } from "./fixtures/landing-data";

const now = Date.parse(live.now);
const latest = [1, 2, 3, 4, 5].map((number) => ({
  ...live.latest[0], number, district: { code: "chilonzor" as const, name: "Raw district" },
  seen_at: new Date(now - number * 60_000 - 30_000).toISOString(),
  tone: number === 4 ? "same" : "good",
}));
const snapshot: NonNullable<LiveSnapshot> = {
  source: "stub", data: { ...live, latest, showcase: { rent: [], sale: [] } },
};

function view(data: LiveSnapshot) {
  return (
    <NextIntlClientProvider locale="en" messages={getLandingMessages("en")} timeZone="UTC">
      <LiveSection locale="en" live={data} name="Test brand" botUsername="test_bot" />
    </NextIntlClientProvider>
  );
}

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

function mount(data: LiveSnapshot, reduced = false) {
  vi.useFakeTimers({ now: new Date("2031-02-03T20:05:00Z") });
  const disconnect = vi.fn();
  let report: IntersectionObserverCallback;
  vi.stubGlobal("IntersectionObserver", class {
    constructor(callback: IntersectionObserverCallback, options: IntersectionObserverInit) {
      expect(options.threshold).toBe(0.35);
      report = callback;
    }
    observe(node: Element) { expect(node.id).toBe("live"); }
    disconnect = disconnect;
  });
  vi.stubGlobal("matchMedia", () => ({ matches: reduced, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
  const { container, unmount } = render(view(data));
  return {
    container, unmount, disconnect,
    pushes: () => [...container.querySelectorAll(".live-push")],
    ratio: (ratio: number) => act(() => report([{
      intersectionRatio: ratio, isIntersecting: ratio > 0,
    } as IntersectionObserverEntry], {} as IntersectionObserver)),
    advance: (ms: number) => act(() => vi.advanceTimersByTime(ms)),
  };
}

it("prerenders exactly one branded example, the final count and a decorative clock", () => {
  const doc = new DOMParser().parseFromString(renderToStaticMarkup(view(snapshot)), "text/html");
  const pushes = doc.querySelectorAll(".live-push");
  expect(pushes).toHaveLength(1);
  for (const text of ["Test brand", "2-room apartment", "Mirabad", "$600/mo", "−23%", "just now"]) {
    expect(pushes[0].textContent).toContain(text);
  }
  expect(pushes[0].getAttribute("href")).toBe("https://t.me/test_bot?start=s_web");
  expect(doc.querySelector(".phone-lock-clock")?.textContent).toBe("9:41");
  expect(doc.querySelector("#live-count b")?.textContent).toBe("110");
  expect(doc.querySelector("[data-demo-marker]")).toBeTruthy();
});

it("drips the newest four oldest first, pauses below 35% and releases every timer on unmount", () => {
  const { container, ratio, pushes, advance, unmount, disconnect } = mount(snapshot);
  ratio(0.349);
  advance(2000);
  expect(pushes()[0].textContent).toContain("Mirabad");
  expect(vi.getTimerCount()).toBe(0);
  ratio(0.35);
  expect(pushes()).toHaveLength(1);
  expect(pushes()[0].textContent).toContain("Chilanzar");
  expect(pushes()[0].querySelector(".phone-mark")).toBeNull();
  expect(pushes()[0].getAttribute("href")).toBe("https://t.me/test_bot?startapp=l_4-web");
  advance(999);
  expect(pushes()).toHaveLength(1);
  advance(1);
  expect(pushes()).toHaveLength(2);
  expect(pushes()[1].textContent).toContain("−12%");
  advance(200);
  expect(container.querySelector("#live-count b")?.textContent).toBe("110");
  ratio(0.34);
  expect(vi.getTimerCount()).toBe(0);
  advance(6000);
  expect(pushes()).toHaveLength(2);
  ratio(0.6);
  advance(2000);
  expect(pushes().map((anchor) => anchor.getAttribute("href"))).toEqual(
    [4, 3, 2, 1].map((number) => `https://t.me/test_bot?startapp=l_${number}-web`),
  );
  expect(vi.getTimerCount()).toBe(1);
  ratio(0);
  expect(vi.getTimerCount()).toBe(0);
  ratio(1);
  expect(vi.getTimerCount()).toBe(1);
  unmount();
  expect(disconnect).toHaveBeenCalledOnce();
  expect(vi.getTimerCount()).toBe(0);
});

it("shows all available pushes at once with reduced motion and updates ages on snapshot time every 30 s", () => {
  const { container, ratio, pushes, advance } = mount({
    ...snapshot, data: { ...snapshot.data, latest: latest.slice(0, 2), day: 90, week: 480 },
  }, true);
  ratio(1);
  expect(pushes()).toHaveLength(2);
  expect(container.querySelector("#live-count")?.textContent).toContain("480 new apartments");
  expect(container.querySelector("#live-count")?.textContent).toContain(getLandingMessages("en").count.week);
  expect(container.querySelector(".phone-lock-clock")?.textContent).toBe("01:05");
  expect(container.querySelector(".phone-lock-date")?.textContent).toBe("Tuesday 4 February");
  expect(pushes()[0].textContent).toContain("2 min ago");
  vi.setSystemTime(new Date("2032-01-01T10:00:00Z"));
  advance(29_999);
  expect(pushes()[0].textContent).toContain("2 min ago");
  advance(1);
  expect(pushes()[0].textContent).toContain("3 min ago");
  expect(container.querySelector(".phone-lock-clock")?.textContent).toBe("15:00");
  expect(vi.getTimerCount()).toBe(1);
});

it("cancels an active drip and count-up when the document is hidden", () => {
  const { ratio, pushes, advance, container } = mount(snapshot);
  ratio(0.5);
  advance(600);
  const interim = Number(container.querySelector("#live-count b")?.textContent);
  expect(interim).toBeGreaterThan(90);
  expect(interim).toBeLessThan(110);
  const hidden = vi.spyOn(document, "hidden", "get").mockReturnValue(true);
  act(() => { document.dispatchEvent(new Event("visibilitychange")); });
  expect(vi.getTimerCount()).toBe(0);
  advance(5000);
  expect(pushes()).toHaveLength(1);
  hidden.mockReturnValue(false);
  act(() => { document.dispatchEvent(new Event("visibilitychange")); });
  advance(1000);
  expect(pushes()).toHaveLength(2);
  expect(container.querySelector("#live-count b")?.textContent).toBe("110");
});

it("keeps the example on failure but removes it for a valid empty snapshot", () => {
  const missing = mount(null);
  missing.ratio(1);
  expect(missing.pushes()[0].textContent).toContain("Mirabad");
  expect(missing.container.querySelector("#live-count, [data-demo-marker]")).toBeNull();
  missing.unmount();
  const empty = mount({ ...snapshot, data: { ...snapshot.data, day: 1, week: 99, latest: [] } });
  empty.ratio(1);
  expect(empty.pushes()).toHaveLength(0);
  expect(empty.container.querySelector("#live-count")).toBeNull();
});

it("omits placeholder claims with DEV-039 on", () => {
  const saved = devFlags.dev039NoPlaceholderNumbers;
  try {
    Object.assign(devFlags, { dev039NoPlaceholderNumbers: true });
    const missing = renderToStaticMarkup(view(null));
    expect(missing).not.toContain("live-push");
    expect(renderToStaticMarkup(view(snapshot))).toContain("startapp=l_4-web");
  } finally {
    Object.assign(devFlags, { dev039NoPlaceholderNumbers: saved });
  }
});
