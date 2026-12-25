import { fakeTelegram, syntheticInitData, type FakeTelegram } from "@homi/testing";
import { act, cleanup, render } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";

import { resolveGate } from "@/features/gates/resolveGate";

import { cityOf } from "../helpers/reference";

const FILTER_PARAM = "f_rent-ctashkent-dyunusobod-r2-m700-o-web";
const FILTER_HREF = "/?city=tashkent&owner=owners&districts=yunusobod&rooms_min=2&rooms_max=2&price_max=700";
const TASHKENT = cityOf({ districts: [{ code: "yunusobod", name: "Юнусабад" }] });
const FILTER_REFERENCE = { loaded: true, settled: true, cities: [TASHKENT] };

const state = vi.hoisted(() => ({
  status: "booting",
  me: null as { locale: string } | null,
  locale: "ru",
  push: vi.fn(),
  // The router's replace: the address changes, the search parameters follow on the next render.
  replace: vi.fn((href: string) => window.history.replaceState(null, "", `/ru${href.replace(/^\/(?=\?|$)/, "")}`)),
}));
vi.mock("@/lib/session/SessionProvider", () => ({ useSession: () => ({ status: state.status, me: state.me }) }));
vi.mock("@/lib/navigation/nav", () => ({ nav: { push: state.push, replace: state.replace } }));
vi.mock("next-intl", () => ({ useLocale: () => state.locale }));
vi.mock("next/navigation", () => ({ useSearchParams: () => new URLSearchParams(window.location.search), usePathname: () => window.location.pathname }));

let fake: FakeTelegram | null = null;

async function mount(address: string, startParam?: string) {
  window.history.replaceState(null, "", address);
  fake = fakeTelegram({ initData: syntheticInitData({}, { startParam }) });
  vi.resetModules();
  const { LaunchRedirector } = await import("@/features/shell/LaunchRedirector");
  const launch = await import("@/lib/deeplinks/launch");
  const view = render(<LaunchRedirector />);
  return { launch, rerender: () => view.rerender(<LaunchRedirector />) };
}

afterEach(() => {
  vi.clearAllTimers();
  vi.useRealTimers();
  cleanup();
  fake?.uninstall();
  fake = null;
  state.status = "booting";
  state.push.mockReset();
  state.replace.mockClear();
  window.history.replaceState(null, "", "/");
  // The launch mark of WP-36 lives in `sessionStorage`, which outlives `vi.resetModules()`.
  state.me = null;
  state.locale = "ru";
  window.sessionStorage.clear();
});

describe("LaunchRedirector (TMA-010 … TMA-012)", () => {
  it("opens the listing of start_param over the feed once the session is ready, once per launch", async () => {
    const { rerender } = await mount("/ru", "l_42-web");
    expect(state.push).not.toHaveBeenCalled();

    state.status = "ready";
    rerender();
    rerender();

    expect(state.push.mock.calls).toEqual([["/listing/42"]]);
  });

  it("waits until the page has the saved language: a layer pushed before would keep the old locale's address", async () => {
    state.status = "ready";
    state.me = { locale: "uz" };
    const { rerender } = await mount("/ru", "l_42");
    expect(state.push).not.toHaveBeenCalled();

    state.locale = "uz";
    rerender();
    expect(state.push.mock.calls).toEqual([["/listing/42"]]);
  });

  it("does not wait on a layer the user opened meanwhile: it stays in the old language until it closes", async () => {
    state.status = "ready";
    state.me = { locale: "uz" };
    const { rerender } = await mount("/ru", "l_42");
    const { pushEntry } = await import("@/lib/navigation/history");
    pushEntry("/ru/listing/5");
    window.history.replaceState(null, "", "/ru/listing/5");
    rerender();
    expect(state.push.mock.calls).toEqual([["/listing/42"]]);
  });

  it("?listing= first leaves the address by a replace, then opens the listing", async () => {
    state.status = "ready";
    const { rerender } = await mount("/ru?listing=7&news=pets&deal=rent");

    expect(state.replace.mock.calls).toEqual([["/?deal=rent"]]);
    expect(state.push).not.toHaveBeenCalled();
    rerender();

    expect(state.push.mock.calls).toEqual([["/listing/7"]]);
    expect(window.location.pathname + window.location.search).toBe("/ru?deal=rent");
  });

  it("?news=pets without a listing opens the filters on the pets section", async () => {
    state.status = "ready";
    const { rerender } = await mount("/ru?news=pets");
    rerender();

    expect(state.push.mock.calls).toEqual([["/filters?focus=pets"]]);
    expect(window.location.search).toBe("");
  });

  it("waits while the launch gate of WP-23 is closed", async () => {
    let open = false;
    window.history.replaceState(null, "", "/ru?listing=9");
    vi.resetModules();
    const launch = await import("@/lib/deeplinks/launch");
    launch.setLaunchGate(() => open);
    fake = fakeTelegram();
    state.status = "ready";
    const { LaunchRedirector } = await import("@/features/shell/LaunchRedirector");
    const view = render(<LaunchRedirector />);
    expect(state.push).not.toHaveBeenCalled();

    open = true;
    act(() => launch.releaseLaunchGate());
    expect(state.replace.mock.calls).toEqual([["/"]]);
    view.rerender(<LaunchRedirector />);

    expect(state.push.mock.calls).toEqual([["/listing/9"]]);
  });

  it("does nothing for a plain launch", async () => {
    state.status = "ready";
    await mount("/ru/map");
    expect(state.push).not.toHaveBeenCalled();
  });

  it("waits for the reference store, then replaces the address once for a filter", async () => {
    state.status = "ready";
    const { launch, rerender } = await mount("/ru?listing=7&owner=new&news=pets", FILTER_PARAM);
    const { feedReference } = await import("../helpers/reference");
    expect(launch.launchPending()).toBe(true);
    expect(state.replace).not.toHaveBeenCalled();
    expect(state.push).not.toHaveBeenCalled();

    act(() => feedReference({ cities: [TASHKENT] }));
    rerender();
    expect(state.replace.mock.calls).toEqual([[FILTER_HREF]]);
    expect(state.push).not.toHaveBeenCalled();
    expect(launch.launchPending(FILTER_REFERENCE)).toBe(false);
    expect(launch.hasLaunchCity(false)).toBe(true);
  });

  it.each(["failed", "unknown"])("acts as a plain launch with a %s reference city", async (result) => {
    state.status = "ready";
    const { launch } = await mount("/ru", FILTER_PARAM);
    const { feedReference } = await import("../helpers/reference");
    act(() => feedReference({ reference: result === "failed" ? null : {}, cities: [cityOf({ code: "andijan" })] }));

    expect(launch.launchPending()).toBe(false);
    expect(launch.hasLaunchCity(false)).toBe(false);
    expect(state.replace).not.toHaveBeenCalled();
    expect(state.push).not.toHaveBeenCalled();
  });

  it("removes the news launch parameter without opening a target when the filter city is unknown", async () => {
    state.status = "ready";
    const { rerender } = await mount("/ru?news=pets&owner=owners", "f_rent-cunknown");
    const { feedReference } = await import("../helpers/reference");
    act(() => feedReference({ cities: [TASHKENT] }));
    rerender();

    expect(window.location.pathname + window.location.search).toBe("/ru?owner=owners");
    expect(state.replace.mock.calls).toEqual([["/?owner=owners"]]);
    expect(state.push).not.toHaveBeenCalled();
  });

  it("cleans the address at the reference timeout and ignores a late city", async () => {
    vi.useFakeTimers();
    state.status = "ready";
    const { launch } = await mount("/ru?news=pets", FILTER_PARAM);
    const { feedReference } = await import("../helpers/reference");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(launch.LAUNCH_PENDING_MS);
    });
    expect(launch.launchPending()).toBe(false);
    expect(window.location.search).toBe("");
    act(() => feedReference({ cities: [TASHKENT] }));

    expect(state.replace.mock.calls).toEqual([["/"]]);
    expect(state.push).not.toHaveBeenCalled();
    expect(launch.hasLaunchCity(false)).toBe(false);
  });
});

describe("launchTarget (the one rule of LaunchRedirector and launchPending)", () => {
  it("is the listing, else the filters on the pets section for ?news=pets, else nothing", async () => {
    const { launchTarget } = await import("@/lib/deeplinks/launch");
    const { parseLaunch } = await import("@/lib/deeplinks/parse");
    const withStart = syntheticInitData({}, { startParam: "l_42-web" });

    expect(launchTarget(parseLaunch(withStart, "?listing=7&news=pets"))).toBe("/listing/42");
    expect(launchTarget(parseLaunch("", "?listing=7&news=pets"))).toBe("/listing/7");
    expect(launchTarget(parseLaunch("", "?news=pets"))).toBe("/filters?focus=pets");
    expect(launchTarget(parseLaunch("", "?news=other"))).toBeNull();
    expect(launchTarget(parseLaunch("", ""))).toBeNull();
  });
});

describe("launchPending (WP-23, D-S-8, BR-APP-055)", () => {
  async function fresh(address: string, startParam?: string) {
    window.history.replaceState(null, "", address);
    fake = fakeTelegram({ initData: syntheticInitData({}, { startParam }) });
    vi.resetModules();
    return import("@/lib/deeplinks/launch");
  }

  it("a plain launch, or ?news= other than pets, is never pending", async () => {
    for (const address of ["/ru", "/ru/map?deal=sale", "/ru?news=other"]) {
      const launch = await fresh(address);
      expect(launch.launchPending(), address).toBe(false);
      launch.consumeLaunch();
      expect(launch.launchPending(), address).toBe(false);
      fake?.uninstall();
      fake = null;
    }
  });

  it("a city-only filter needs the feed path and an explicit matching city before being marked", async () => {
    const launch = await fresh("/ru", "f_rent-ctashkent");
    expect(launch.launchPending(FILTER_REFERENCE)).toBe(true);
    expect(launch.hasLaunchCity(true)).toBe(true);
    launch.consumeLaunch({ city: TASHKENT });

    for (const address of ["/ru", "/ru/map?city=tashkent", "/ru?city=tashkent&rooms_min=2"]) {
      window.history.replaceState(null, "", address);
      expect(launch.launchPending(), address).toBe(true);
      expect(window.sessionStorage.getItem("homi-launch-done")).toBeNull();
    }
    window.history.replaceState(null, "", "/ru?sort=new&city=tashkent");
    expect(launch.launchPending()).toBe(false);
    expect(launch.hasLaunchCity(false)).toBe(true);
  });

  it("shares the wait bound between the reference load and committing the replace", async () => {
    vi.useFakeTimers();
    const launch = await fresh("/ru", FILTER_PARAM);
    expect(launch.launchPending()).toBe(true);
    await vi.advanceTimersByTimeAsync(launch.LAUNCH_PENDING_MS - 1);
    expect(launch.launchPending(FILTER_REFERENCE)).toBe(true);
    launch.consumeLaunch({ city: TASHKENT });
    expect(launch.launchPending()).toBe(true);
    await vi.advanceTimersByTimeAsync(1);
    expect(launch.launchPending()).toBe(false);
    expect(launch.hasLaunchCity(false)).toBe(false);
  });

  it("a listing of start_param is pending until the push of the redirect is committed, and stays done after Back", async () => {
    const launch = await fresh("/ru", "l_42-web");
    expect(launch.launchPending()).toBe(true);

    launch.consumeLaunch();
    expect(launch.launchPending()).toBe(true);

    window.history.pushState(null, "", "/ru/listing/42");
    expect(launch.launchPending()).toBe(false);

    window.history.replaceState(null, "", "/ru");
    expect(launch.launchPending()).toBe(false);
  });

  it("does not count the history: Telegram Web's iframe at Chromium's cap of 50 entries still ends it", async () => {
    const length = vi.spyOn(History.prototype, "length", "get").mockReturnValue(50);
    const launch = await fresh("/ru", "l_42-web");
    launch.consumeLaunch();
    expect(launch.launchPending()).toBe(true);

    window.history.pushState(null, "", "/ru/listing/42");
    expect(launch.launchPending()).toBe(false);

    window.history.replaceState(null, "", "/ru");
    expect(launch.launchPending()).toBe(false);
    length.mockRestore();
  });

  it("an address other than the target does not end it", async () => {
    const launch = await fresh("/ru", "l_42-web");
    launch.consumeLaunch();
    for (const address of ["/ru/map", "/ru/listing/43", "/ru/filters?focus=pets"]) {
      window.history.pushState(null, "", address);
      expect(launch.launchPending(), address).toBe(true);
    }
  });

  it("?listing= and ?news=pets stay pending through the replace that drops them", async () => {
    for (const [address, target] of [
      ["/ru?listing=7&deal=rent", "/ru/listing/7"],
      ["/ru?news=pets", "/ru/filters?focus=pets"],
    ]) {
      const launch = await fresh(address);
      expect(launch.launchPending(), address).toBe(true);

      launch.consumeLaunch();
      window.history.replaceState(null, "", "/ru?deal=rent");
      expect(launch.launchPending(), address).toBe(true);

      window.history.pushState(null, "", target);
      expect(launch.launchPending(), address).toBe(false);
      fake?.uninstall();
      fake = null;
    }
  });

  it("?listing= stays pending while a gate route without the query is shown before the redirect", async () => {
    const launch = await fresh("/ru?listing=7");
    window.history.replaceState(null, "", "/uz/welcome/language");
    expect(launch.launchPending()).toBe(true);

    window.history.replaceState(null, "", "/uz?listing=7");
    launch.consumeLaunch();
    expect(launch.launchPending()).toBe(true);
  });

  it("a launch consumed where its query got lost opens nothing and is not pending", async () => {
    const launch = await fresh("/ru?listing=7");
    window.history.replaceState(null, "", "/ru/map");
    launch.consumeLaunch();
    expect(launch.launchPending()).toBe(false);
  });

  it("follows LaunchRedirector: pending until its push lands, also while the launch gate is closed", async () => {
    state.push.mockImplementation((href: string) => window.history.pushState(null, "", `/ru${href}`));
    let open = false;
    const launch = await fresh("/ru", "l_5");
    launch.setLaunchGate(() => open);
    state.status = "ready";
    const { LaunchRedirector } = await import("@/features/shell/LaunchRedirector");
    render(<LaunchRedirector />);
    expect(launch.launchPending()).toBe(true);

    open = true;
    act(() => launch.releaseLaunchGate());

    expect(state.push.mock.calls).toEqual([["/listing/5"]]);
    expect(launch.launchPending()).toBe(false);
  });

  it("a landed push still ends the launch before the bound, and the bound does not bring it back", async () => {
    vi.useFakeTimers();
    const launch = await fresh("/ru", "l_42-web");
    await vi.advanceTimersByTimeAsync(launch.LAUNCH_PENDING_MS);
    expect(launch.launchPending()).toBe(true);

    launch.consumeLaunch();
    await vi.advanceTimersByTimeAsync(launch.LAUNCH_PENDING_MS - 1);
    expect(launch.launchPending()).toBe(true);

    window.history.pushState(null, "", "/ru/listing/42");
    expect(launch.launchPending()).toBe(false);

    await vi.advanceTimersByTimeAsync(launch.LAUNCH_PENDING_MS);
    window.history.replaceState(null, "", "/ru");
    expect(launch.launchPending()).toBe(false);
  });

  it("a push that never lands stops being pending at the bound, and the city gate can then fire", async () => {
    vi.useFakeTimers();
    const launch = await fresh("/ru", "l_42-web");
    function Probe() {
      return <span data-version={launch.useLaunchGate()} />;
    }
    const view = render(<Probe />);
    const version = () => view.container.querySelector("span")!.getAttribute("data-version");
    const before = version();

    launch.consumeLaunch();
    window.history.pushState(null, "", "/ru/map");
    await vi.advanceTimersByTimeAsync(launch.LAUNCH_PENDING_MS - 1);
    expect(launch.launchPending()).toBe(true);

    await act(async () => {
      await vi.advanceTimersByTimeAsync(1);
    });
    expect(launch.launchPending()).toBe(false);
    expect(window.location.pathname).toBe("/ru/map");
    expect(version()).not.toBe(before);
    expect(
      resolveGate({
        status: "ready",
        me: { locale: "uz", locale_chosen: true, city_chosen: false },
        reason: null,
        locale: "uz",
        pathname: "/map",
        searchParams: new URLSearchParams(),
        citiesCount: 3,
        localePicked: false,
        cityPicked: false,
        launchPending: launch.launchPending(),
        launchCity: false,
        telegramLocale: "en",
        returnTo: null,
      }),
    ).toEqual({ href: "/welcome/city", locale: "uz" });
  });
});

/** A launch's data with another `hash`: a new launch of the same link (Q-APP-029). */
function withHash(initData: string, hash: string): string {
  const params = new URLSearchParams(initData);
  params.set("hash", hash);
  return params.toString();
}

describe("the launch mark (WP-36, BR-APP-106, TMA-010)", () => {
  /** A fresh evaluation of the module (a document reload) inside the launch of `initData`. */
  async function reloadIn(address: string, initData: string) {
    window.history.replaceState(null, "", address);
    fake?.uninstall();
    fake = fakeTelegram({ initData });
    vi.resetModules();
    return {
      launch: await import("@/lib/deeplinks/launch"),
      storage: await import("@/lib/storage"),
    };
  }

  /** The launch opens its listing: consumed, then the address shows the target. */
  function open(launch: typeof import("@/lib/deeplinks/launch"), number: number): void {
    launch.consumeLaunch();
    window.history.pushState(null, "", `/ru/listing/${number}`);
    launch.launchPending();
  }

  const initData = syntheticInitData({}, { startParam: "l_42-web" });

  it("marks the filter parameter by its digest on landing and reopens it with a new hash", async () => {
    const data = syntheticInitData({}, { startParam: FILTER_PARAM });
    const { launch, storage } = await reloadIn("/ru", data);
    const { parseLaunch } = await import("@/lib/deeplinks/parse");
    const parsed = parseLaunch(data, "");
    expect(launch.launchTarget(parsed, TASHKENT)).toBe(FILTER_HREF);
    launch.consumeLaunch({ city: TASHKENT });
    expect(storage.storageGet("homi-launch-done")).toBeNull();

    window.history.replaceState(null, "", `/ru${FILTER_HREF.slice(1)}`);
    expect(launch.launchPending()).toBe(false);
    expect(storage.storageGet("homi-launch-done")).toMatch(/^[0-9a-z]+:f_:[0-9a-z]+$/);
    expect(launch.launchTarget(parsed, TASHKENT)).toBeNull();

    const same = await reloadIn("/ru?city=tashkent&price_max=900", data);
    expect(same.launch.launchTarget(parsed, TASHKENT)).toBeNull();
    expect(same.launch.hasLaunchCity(false)).toBe(true);

    const plain = await reloadIn("/ru", syntheticInitData());
    expect(plain.launch.hasLaunchCity(false)).toBe(false);
    const next = await reloadIn("/ru", syntheticInitData({}, { startParam: FILTER_PARAM, hash: "b".repeat(64) }));
    expect(next.launch.launchTarget(parsed, TASHKENT)).toBe(FILTER_HREF);
    expect(next.launch.hasLaunchCity(false)).toBe(false);
  });

  it("stores a launch mark without the raw f_ parameter or its ignored suffix", async () => {
    const data = syntheticInitData({}, { startParam: "f_rent-ctashkent-ignored" });
    const { launch } = await reloadIn("/ru", data);
    launch.consumeLaunch({ city: TASHKENT });
    window.history.replaceState(null, "", "/ru?city=tashkent");
    expect(launch.launchPending()).toBe(false);

    const mark = window.sessionStorage.getItem("homi-launch-done");
    expect(mark).not.toBeNull();
    expect(mark).not.toContain("f_rent-ctashkent");
    expect(mark).not.toContain("ignored");
    const same = await reloadIn("/ru", data);
    expect(same.launch.hasLaunchCity(false)).toBe(true);

    const other = await reloadIn("/ru", syntheticInitData({}, { startParam: "f_rent-ctashkent-other" }));
    expect(other.launch.hasLaunchCity(false)).toBe(false);
  });

  it("is written once the address has shown the listing, not before; it holds a digest and the number, never the hash", async () => {
    const { launch, storage } = await reloadIn("/ru", initData);
    launch.consumeLaunch();
    expect(storage.storageGet("homi-launch-done")).toBeNull();

    window.history.pushState(null, "", "/ru/listing/43");
    launch.launchPending();
    expect(storage.storageGet("homi-launch-done")).toBeNull();

    window.history.pushState(null, "", "/ru/listing/42");
    launch.launchPending();
    const mark = storage.storageGet("homi-launch-done");
    const hash = new URLSearchParams(initData).get("hash")!;

    expect(mark).toMatch(/^[0-9a-z]+:42$/);
    expect(mark).not.toContain(hash);
    expect(mark).not.toMatch(/hash=|auth_date=|query_id=|user=/);
    expect(storage.looksSecret(mark!)).toBe(false);
    expect(window.sessionStorage.getItem("homi-launch-done")).toBe(mark);
    expect(window.localStorage.getItem("homi-launch-done")).toBeNull();
  });

  it("a reload inside the same launch opens nothing: no target, not pending, no push", async () => {
    const first = await reloadIn("/ru", initData);
    open(first.launch, 42);

    const { launch } = await reloadIn("/ru", initData);
    const { parseLaunch } = await import("@/lib/deeplinks/parse");

    expect(launch.launchTarget(parseLaunch(initData, ""))).toBeNull();
    expect(launch.launchPending()).toBe(false);
    launch.consumeLaunch();
    expect(launch.launchPending()).toBe(false);
  });

  it("launchListing (WP-38) names the opened listing after consumeLaunch and after the address showed it", async () => {
    const { launch } = await reloadIn("/ru", initData);
    expect(launch.launchListing()).toBeNull();

    open(launch, 42);

    expect(launch.launchPending()).toBe(false);
    expect(launch.launchListing()).toBe(42);
  });

  it("launchListing is null after a reload inside the launch, for ?news=pets and for a plain launch", async () => {
    const first = await reloadIn("/ru", initData);
    open(first.launch, 42);
    const reloaded = await reloadIn("/ru", initData);
    reloaded.launch.consumeLaunch();
    expect(reloaded.launch.launchListing()).toBeNull();

    for (const address of ["/ru?news=pets", "/ru"]) {
      const { launch } = await reloadIn(address, syntheticInitData({}, {}));
      launch.consumeLaunch();
      expect(launch.launchListing()).toBeNull();
    }
  });

  it("LaunchRedirector pushes nothing after the reload", async () => {
    const first = await reloadIn("/ru", initData);
    open(first.launch, 42);
    window.history.replaceState(null, "", "/ru");
    fake?.uninstall();
    fake = null;

    state.status = "ready";
    await mount("/ru", "l_42-web");

    expect(state.push).not.toHaveBeenCalled();
  });

  it("a new launch (another hash) opens the listing again, and so does another number", async () => {
    const first = await reloadIn("/ru", initData);
    open(first.launch, 42);

    const other = await reloadIn("/ru", withHash(initData, "f".repeat(64)));
    other.launch.consumeLaunch();
    expect(other.launch.launchPending()).toBe(true);

    const { launch } = await reloadIn("/ru", syntheticInitData({}, { startParam: "l_43-web" }));
    launch.consumeLaunch();
    expect(launch.launchPending()).toBe(true);
  });

  it("?news=pets is not marked", async () => {
    const pets = await reloadIn("/ru?news=pets", syntheticInitData({}));
    pets.launch.consumeLaunch();
    window.history.pushState(null, "", "/ru/filters?focus=pets");
    pets.launch.launchPending();

    expect(pets.storage.storageGet("homi-launch-done")).toBeNull();
  });

  it("a sessionStorage that throws reads as not opened yet", async () => {
    const first = await reloadIn("/ru", initData);
    open(first.launch, 42);
    const blocked = vi.spyOn(window, "sessionStorage", "get").mockImplementation(() => {
      throw new DOMException("blocked", "SecurityError");
    });
    try {
      const { launch } = await reloadIn("/ru", initData);
      launch.consumeLaunch();
      expect(launch.launchPending()).toBe(true);
      window.history.pushState(null, "", "/ru/listing/42");
      expect(launch.launchPending()).toBe(false);
    } finally {
      blocked.mockRestore();
    }
  });
});

describe("launchMapOptions (TMA-012)", () => {
  async function opened(address: string) {
    window.history.replaceState(null, "", address);
    fake = fakeTelegram({ initData: syntheticInitData({}) });
    vi.resetModules();
    return import("@/lib/deeplinks/launch");
  }

  it("reads ?map= and ?mapdebug of the launch query, also after the address dropped them", async () => {
    const launch = await opened("/ru?map=gl&mapdebug");
    window.history.replaceState(null, "", "/ru/map?deal=rent");

    expect(launch.launchMapOptions()).toEqual({ override: "gl", debug: true });
  });

  it("an address set after the launch does not count", async () => {
    const launch = await opened("/ru");
    window.history.replaceState(null, "", "/ru/map?map=leaflet&mapdebug");

    expect(launch.launchMapOptions()).toEqual({ override: null, debug: false });
  });

  it("an unknown ?map= value is no override", async () => {
    const launch = await opened("/ru?map=svg");
    expect(launch.launchMapOptions().override).toBeNull();
  });

  it("?mapdebug is off in a production build", async () => {
    vi.stubEnv("NEXT_PUBLIC_APP_ENV", "production");
    try {
      const launch = await opened("/ru?map=auto&mapdebug");
      expect(launch.launchMapOptions()).toEqual({ override: "auto", debug: false });
    } finally {
      vi.unstubAllEnvs();
    }
  });
});
