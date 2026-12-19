import { getLandingMessages } from "@homi/i18n";
import { act, cleanup, render } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import type { ReactNode } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, expect, it, vi } from "vitest";

import { FinalBlock } from "../components/landing/FinalBlock";
import { Hero } from "../components/landing/Hero";
import { COUNT_MS, type LiveSnapshot } from "../lib/landing/counter";
import { live } from "./fixtures/landing-data";

const snapshot: LiveSnapshot = { source: "stub", data: { ...live, latest: [], showcase: { rent: [], sale: [] } } };
const qr = { src: "/img/qr-placeholder.svg", href: "https://t.me/test_bot" };
const final = <FinalBlock locale="en" live={snapshot} qr={qr} botUsername="test_bot" />;
const hero = <Hero locale="en" live={snapshot} botUsername="test_bot" />;

function view(children: ReactNode) {
  return <NextIntlClientProvider locale="en" messages={getLandingMessages("en")} timeZone="UTC">{children}</NextIntlClientProvider>;
}

function trackVisibility(reducedMotion = false) {
  vi.useFakeTimers({ toFake: ["performance", "requestAnimationFrame", "cancelAnimationFrame"] });
  const requestFrame = vi.spyOn(window, "requestAnimationFrame");
  let notify: IntersectionObserverCallback | undefined;
  const observe = vi.fn();
  const disconnect = vi.fn(() => { notify = undefined; });
  vi.stubGlobal("IntersectionObserver", class {
    constructor(callback: IntersectionObserverCallback) { notify = callback; }
    observe = observe;
    disconnect = disconnect;
  });
  vi.stubGlobal("matchMedia", () => ({ matches: reducedMotion }));

  return {
    observe, disconnect, requestFrame,
    intersect: (isIntersecting: boolean) => act(() => {
      notify?.([{ isIntersecting } as IntersectionObserverEntry], {} as IntersectionObserver);
    }),
    advance: (ms: number) => act(() => vi.advanceTimersByTime(ms)),
  };
}

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

it("includes both counts at their final value in the server HTML", () => {
  const doc = new DOMParser().parseFromString(renderToStaticMarkup(view(<>{hero}{final}</>)), "text/html");
  expect(doc.querySelector(".landing-hero [data-live-count]")?.textContent).toBe("110");
  expect(doc.querySelector('#landing-final [aria-live="off"] [data-live-count]')?.textContent).toBe("110");
});

it("starts the final count at zero on first intersection and reaches the server value once", async () => {
  const { observe, disconnect, requestFrame, intersect, advance } = trackVisibility();
  const { container } = await act(async () => render(view(final)));
  const count = container.querySelector("[data-live-count]");
  const section = container.querySelector("#landing-final");
  expect(observe).toHaveBeenCalledExactlyOnceWith(section);
  intersect(false);
  expect(count?.textContent).toBe("110");
  expect(requestFrame).not.toHaveBeenCalled();

  intersect(true);
  expect(disconnect).toHaveBeenCalledOnce();
  expect(count?.textContent).toBe("0");
  advance(COUNT_MS / 2);
  expect(Number(count?.textContent)).toBeGreaterThan(0);
  expect(Number(count?.textContent)).toBeLessThan(110);
  advance(COUNT_MS / 2 + 16);
  expect(count?.textContent).toBe("110");

  requestFrame.mockClear();
  intersect(false);
  intersect(true);
  expect(observe).toHaveBeenCalledTimes(1);
  expect(requestFrame).not.toHaveBeenCalled();
  expect(count?.textContent).toBe("110");
});

it("shows the final value immediately without frames under reduced motion", async () => {
  const { requestFrame, intersect } = trackVisibility(true);
  const { container } = await act(async () => render(view(final)));
  const count = container.querySelector("[data-live-count]");
  expect(count?.textContent).toBe("110");
  intersect(true);
  expect(count?.textContent).toBe("110");
  expect(requestFrame).not.toHaveBeenCalled();
});

it("shows the hero count without observing or animating it", async () => {
  const { observe, requestFrame, intersect, advance } = trackVisibility();
  const { container } = await act(async () => render(view(hero)));
  const count = container.querySelector("[data-live-count]");
  expect(count?.textContent).toBe("110");
  intersect(true);
  advance(COUNT_MS);
  expect(count?.textContent).toBe("110");
  expect(observe).not.toHaveBeenCalled();
  expect(requestFrame).not.toHaveBeenCalled();
});
