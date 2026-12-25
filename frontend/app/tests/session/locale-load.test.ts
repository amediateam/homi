import { fakeTelegram, syntheticInitData, type FakeTelegram } from "@homi/testing";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const journal = vi.hoisted(() => ({ done: Promise.resolve() }));
vi.mock("@/lib/analytics/journal", () => ({ delivered: () => journal.done }));

import { claimLocaleLoad, loadInLocale, LOCALE_LOAD_GAP_MS, resetLocaleLoad, takeLaunchGoesOn } from "@/lib/session/localeLoad";

const HREF = "/uz/filters?deal=sale&q=a b";
const NOW = 1_800_000_000_000;

let fake: FakeTelegram | null = null;

beforeEach(() => {
  window.sessionStorage.clear();
  resetLocaleLoad();
  journal.done = Promise.resolve();
});

afterEach(() => {
  fake?.uninstall();
  fake = null;
  document.cookie = "NEXT_LOCALE=; path=/; max-age=0";
  vi.restoreAllMocks();
});

describe("claimLocaleLoad", () => {
  it("allows one load of an address, and the next one only after the gap", () => {
    const storage = window.sessionStorage;
    expect(claimLocaleLoad(HREF, NOW, storage)).toBe(true);
    expect(claimLocaleLoad(HREF, NOW + LOCALE_LOAD_GAP_MS - 1, storage)).toBe(false);
    expect(claimLocaleLoad(HREF, NOW + LOCALE_LOAD_GAP_MS, storage)).toBe(true);
  });

  it("another address and a clock that moved back do not hold a load", () => {
    const storage = window.sessionStorage;
    expect(claimLocaleLoad(HREF, NOW, storage)).toBe(true);
    expect(claimLocaleLoad("/uz/sort", NOW + 1, storage)).toBe(true);
    expect(claimLocaleLoad("/uz/sort", NOW - 5_000, storage)).toBe(true);
  });

  it("refuses without a store it can write: the launch data would not survive, and a loop could not be seen", () => {
    expect(claimLocaleLoad(HREF, NOW, null)).toBe(false);
    const full = {
      getItem: () => null,
      setItem: () => {
        throw new DOMException("full", "QuotaExceededError");
      },
    };
    expect(claimLocaleLoad(HREF, NOW, full)).toBe(false);
  });
});

describe("loadInLocale", () => {
  const inTelegram = () => {
    fake = fakeTelegram({ initData: syntheticInitData({}) });
  };

  const settle = () => new Promise((resolve) => setTimeout(resolve));

  it("loads once, stores the locale and says so until the document is gone", async () => {
    inTelegram();
    const load = vi.fn();
    expect(loadInLocale("uz", "/filters?deal=sale", load)).toBe(true);
    expect(loadInLocale("uz", "/filters?deal=sale", load)).toBe(true);
    await settle();
    expect(load.mock.calls).toEqual([["/uz/filters?deal=sale"]]);
    expect(document.cookie).toContain("NEXT_LOCALE=uz");
  });

  it("waits for the journal, and does not load an address that was left meanwhile", async () => {
    inTelegram();
    let done = () => {};
    journal.done = new Promise<void>((resolve) => (done = resolve));
    const load = vi.fn();
    window.history.replaceState(null, "", "/ru/sort");
    expect(loadInLocale("uz", "/sort", load)).toBe(true);
    await settle();
    expect(load).not.toHaveBeenCalled();

    window.history.replaceState(null, "", "/ru");
    done();
    await settle();
    expect(load).not.toHaveBeenCalled();
    expect(takeLaunchGoesOn()).toBe(false);
    expect(loadInLocale("uz", "/filters", load)).toBe(true);
    await settle();
    expect(load.mock.calls).toEqual([["/uz/filters"]]);
  });

  it("does not load the same address again in the next document, nor offline", async () => {
    inTelegram();
    const load = vi.fn();
    loadInLocale("uz", "/sort", load);
    await settle();
    resetLocaleLoad();
    expect(loadInLocale("uz", "/sort", load)).toBe(false);

    vi.spyOn(navigator, "onLine", "get").mockReturnValue(false);
    expect(loadInLocale("uz", "/filters", load)).toBe(false);
    expect(load).toHaveBeenCalledTimes(1);
  });

  it("does not load where the SDK has no launch data: the next document could not sign in", () => {
    const load = vi.fn();
    expect(loadInLocale("uz", "/sort", load)).toBe(false);
    expect(load).not.toHaveBeenCalled();
    expect(takeLaunchGoesOn()).toBe(false);
  });

  it("tells the next document once that the launch goes on in it", async () => {
    inTelegram();
    loadInLocale("uz", "/sort", vi.fn());
    await settle();
    expect(takeLaunchGoesOn()).toBe(true);
    expect(takeLaunchGoesOn()).toBe(false);
  });
});
