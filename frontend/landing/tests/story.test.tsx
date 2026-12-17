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
const pins = { source: "legacy", pins: [
  { number: 1, x: 43.5, y: 55, price_usd: 700, tone: "good" },
  { number: 2, x: 10, y: 10, price_usd: 820, tone: null },
] };

beforeEach(() => {
  vi.stubGlobal("fetch", vi.fn(async () => Response.json(pins)));
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

function renderStory(data: LiveSnapshot = snapshot) {
  return render(
    <NextIntlClientProvider locale="en" messages={messages} timeZone="UTC">
      <Story locale="en" botUsername="homi_ci_bot" live={data} />
    </NextIntlClientProvider>,
  );
}

it("shows a step's screen on the phone when the step is chosen", () => {
  const { container } = renderStory();
  const phone = screen.getByRole("img", { name: messages.phone.aria });
  const sheet = container.querySelector(".phone-sheet")!;
  const step = (name: string) => screen.getByRole("button", { name: new RegExp(`^${name}`) });
  const chosen = () => [...sheet.querySelectorAll("[data-on]")].map((chip) => chip.textContent);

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
  expect(phone.querySelectorAll("a, button, input, [tabindex]")).toHaveLength(0);
});

it("shows no number in the sheet without live data", () => {
  const { container } = renderStory(null);
  fireEvent.click(screen.getByRole("button", { name: /^Filters/ }));
  expect(container.querySelector(".phone-button")!.textContent).toBe("Show");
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
  expect(labels()).toEqual(["$820", "$550"]);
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
