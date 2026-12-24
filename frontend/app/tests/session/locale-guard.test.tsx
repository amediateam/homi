import { fakeTelegram, syntheticInitData, type FakeTelegram } from "@homi/testing";
import { cleanup, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const state = vi.hoisted(() => ({ status: "booting", prepared: true, me: null as null | { locale: string }, locale: "ru", pathname: "/map", replace: vi.fn() }));
vi.mock("@/lib/session/SessionProvider", () => ({ useSession: () => ({ status: state.status, prepared: state.prepared, me: state.me }) }));
vi.mock("next-intl", () => ({ useLocale: () => state.locale }));
vi.mock("@/i18n/navigation", () => ({ usePathname: () => state.pathname, useRouter: () => ({ replace: state.replace }) }));

import { LocaleGuard } from "@/lib/session/LocaleGuard";

let fake: FakeTelegram | null = null;

beforeEach(() => {
  Object.assign(state, { status: "booting", prepared: true, me: null, locale: "ru", pathname: "/map" });
  state.replace.mockReset();
  document.cookie = "NEXT_LOCALE=; max-age=0; path=/";
  window.history.replaceState(null, "", "/ru/map?deal=rent");
});

afterEach(() => {
  cleanup();
  fake?.uninstall();
  fake = null;
});

describe("LocaleGuard (BR-APP-050, 25 §3.4 step 5)", () => {
  it("before sign-in moves an uz Telegram user to /uz while no locale is stored", () => {
    fake = fakeTelegram({ initData: syntheticInitData({ language_code: "uz" }) });
    render(<LocaleGuard />);
    expect(state.replace).toHaveBeenCalledWith("/map?deal=rent", { locale: "uz" });
  });

  it("waits until the launch is prepared: a navigation would be undone by the fragment scrub", () => {
    fake = fakeTelegram({ initData: syntheticInitData({ language_code: "uz" }) });
    state.prepared = false;
    const view = render(<LocaleGuard />);
    expect(state.replace).not.toHaveBeenCalled();

    state.prepared = true;
    view.rerender(<LocaleGuard />);
    expect(state.replace).toHaveBeenCalledWith("/map?deal=rent", { locale: "uz" });
  });

  it("keeps an English Telegram user on ru while the one-detector flag is off", () => {
    fake = fakeTelegram({ initData: syntheticInitData({ language_code: "en" }) });
    render(<LocaleGuard />);
    expect(state.replace).not.toHaveBeenCalled();
  });

  it("does not touch a stored locale before sign-in", () => {
    document.cookie = "NEXT_LOCALE=ru; path=/";
    fake = fakeTelegram({ initData: syntheticInitData({ language_code: "uz" }) });
    render(<LocaleGuard />);
    expect(state.replace).not.toHaveBeenCalled();
  });

  it("after sign-in me.locale wins, and it is checked again on every navigation", () => {
    fake = fakeTelegram({ initData: syntheticInitData({ language_code: "uz" }) });
    Object.assign(state, { status: "ready", me: { locale: "en" } });
    const view = render(<LocaleGuard />);
    expect(state.replace).toHaveBeenLastCalledWith("/map?deal=rent", { locale: "en" });

    state.locale = "en";
    view.rerender(<LocaleGuard />);
    expect(state.replace).toHaveBeenCalledTimes(1);

    // Back lands on an address of the old segment.
    Object.assign(state, { locale: "ru", pathname: "/" });
    window.history.replaceState(null, "", "/ru");
    view.rerender(<LocaleGuard />);
    expect(state.replace).toHaveBeenLastCalledWith("/", { locale: "en" });
  });

  it("does nothing on a gate route, before or after sign-in: GateRedirector navigates there (WP-23, D-S-6)", () => {
    fake = fakeTelegram({ initData: syntheticInitData({ language_code: "uz" }) });
    for (const pathname of ["/welcome/language", "/welcome/city", "/no-access", "/outside"]) {
      state.pathname = pathname;
      state.status = "booting";
      state.me = null;
      const view = render(<LocaleGuard />);
      Object.assign(state, { status: "ready", me: { locale: "en" } });
      view.rerender(<LocaleGuard />);
      view.unmount();
    }
    expect(state.replace).not.toHaveBeenCalled();

    // Out of the gate, me.locale wins again.
    state.pathname = "/";
    window.history.replaceState(null, "", "/ru");
    render(<LocaleGuard />);
    expect(state.replace).toHaveBeenCalledWith("/", { locale: "en" });
  });

  it("does nothing outside Telegram", () => {
    render(<LocaleGuard />);
    expect(state.replace).not.toHaveBeenCalled();
  });
  it("moves once while a move to the wanted locale is underway, and never hands the router a locale segment (WP-33)", () => {
    fake = fakeTelegram({ initData: syntheticInitData({ language_code: "uz" }) });
    // The address is already /en/…, the page's locale is still ru, so next-intl leaves the /en segment in the pathname.
    window.history.replaceState(null, "", "/en/listing/100001");
    Object.assign(state, { status: "ready", me: { locale: "en" }, locale: "ru", pathname: "/en/listing/100001" });
    render(<LocaleGuard />);
    expect(state.replace).not.toHaveBeenCalled();

    cleanup();
    // Another locale's segment left in the pathname is dropped before the move.
    window.history.replaceState(null, "", "/ru/listing/100001");
    Object.assign(state, { status: "ready", me: { locale: "en" }, locale: "uz", pathname: "/ru/listing/100001" });
    render(<LocaleGuard />);
    expect(state.replace).toHaveBeenCalledWith("/listing/100001", { locale: "en" });
  });
});

describe("LocaleGuard: what a locale switch takes from <html> (KI-44)", () => {
  const html = document.documentElement;
  const variable = (name: string) => html.style.getPropertyValue(name);

  /** React renders `<html>` anew with the server's attributes: the classes, the scheme and the inline variables go. */
  function renderedAnew(): void {
    for (const name of ["class", "style", "data-scheme", "data-theme"]) {
      html.removeAttribute(name);
    }
  }

  /** The guard of a new document: the locale it last showed is kept in its module. */
  async function freshGuard() {
    vi.resetModules();
    return (await import("@/lib/session/LocaleGuard")).LocaleGuard;
  }

  beforeEach(() => {
    window.localStorage.clear();
    window.localStorage.setItem("homi-graphics", "lite");
    // No move of its own: the switch is somebody else's (a pick of the settings or of a gate).
    document.cookie = "NEXT_LOCALE=ru; path=/";
    fake = fakeTelegram({ version: "9.0", platform: "ios", colorScheme: "dark", safeArea: { top: 47, bottom: 34 }, contentSafeArea: { top: 46 } });
    fake.webApp.requestFullscreen();
    renderedAnew();
  });

  afterEach(() => {
    renderedAnew();
    window.localStorage.clear();
  });

  it("after a switch the scheme, fullscreen, lite graphics, the insets and Telegram's colours are back", async () => {
    const Guard = await freshGuard();
    const view = render(<Guard />);

    renderedAnew();
    state.locale = "en";
    view.rerender(<Guard />);

    expect(html.dataset.scheme).toBe("dark");
    expect([...html.classList].sort()).toEqual(["fullscreen", "lite"]);
    expect(variable("--tg-safe-area-inset-top")).toBe("47px");
    expect(variable("--tg-safe-area-inset-bottom")).toBe("34px");
    expect(variable("--tg-content-safe-area-inset-top")).toBe("46px");
    expect(variable("--tg-theme-bg-color")).toBe("#212121");
    expect(variable("--tg-theme-secondary-bg-color")).toBe("#181818");
  });

  it("a theme the user chose comes back as well", async () => {
    window.localStorage.setItem("homi-theme", "light");
    const Guard = await freshGuard();
    const view = render(<Guard />);

    renderedAnew();
    state.locale = "en";
    view.rerender(<Guard />);

    expect(html.dataset.theme).toBe("light");
    expect(html.dataset.scheme).toBe("light");
  });

  it("a variable the SDK has written meanwhile is not overwritten", async () => {
    const Guard = await freshGuard();
    const view = render(<Guard />);

    renderedAnew();
    html.style.setProperty("--tg-safe-area-inset-top", "59px");
    state.locale = "en";
    view.rerender(<Guard />);

    expect(variable("--tg-safe-area-inset-top")).toBe("59px");
  });

  it("the first render and a navigation in the same locale leave <html> to the boot script and the Telegram layer", async () => {
    const Guard = await freshGuard();
    const view = render(<Guard />);
    state.pathname = "/saved";
    view.rerender(<Guard />);

    expect(html.getAttributeNames().filter((name) => ["class", "style", "data-scheme"].includes(name))).toEqual([]);
  });
});
