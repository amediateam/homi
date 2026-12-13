import { fakeTelegram, type FakeTelegram } from "@homi/testing";
import { act, cleanup, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const address = vi.hoisted(() => ({ pathname: "/", search: "" }));
vi.mock("@/i18n/navigation", () => ({ usePathname: () => address.pathname }));
vi.mock("next/navigation", () => ({ useSearchParams: () => new URLSearchParams(address.search) }));

import { PullToRefresh } from "@/features/shell/PullToRefresh";
import { PULL_MIN_SPIN_MS, pullAllowedAt, pullPose, settleEasing, SPRING_EASING } from "@/features/shell/usePullToRefresh";
import { clearRecentErrors, recentErrors } from "@/lib/errors/report";
import { kickRefresh, registerRefresh } from "@/lib/ui/shellState";

const TOUCH_EVENTS = ["touchstart", "touchmove", "touchend", "touchcancel"];

let fake: FakeTelegram | null = null;
const unregister: (() => void)[] = [];
const haptics = () =>
  (fake?.calls ?? []).filter((entry) => entry.member.startsWith("HapticFeedback")).map((entry) => `${entry.member}(${String(entry.args[0])})`);

beforeEach(() => {
  address.pathname = "/";
  address.search = "";
  fake = fakeTelegram({ version: "8.0" });
  clearRecentErrors();
  vi.useFakeTimers();
  // jsdom takes `linear()`; each test that wants the spring stubs it in.
  vi.stubGlobal("CSS", { supports: () => false });
});

afterEach(() => {
  cleanup();
  for (const remove of unregister.splice(0)) {
    remove();
  }
  document.body.className = "";
  document.body.replaceChildren();
  fake?.uninstall();
  fake = null;
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

/** Registers `handler` for `path` until the test ends. */
function onRefresh(path: string, handler: () => Promise<unknown> = () => Promise.resolve()) {
  const spy = vi.fn(handler);
  unregister.push(registerRefresh(path, spy));
  return spy;
}

type TouchType = "touchstart" | "touchmove" | "touchend" | "touchcancel";

/** A touch event on `target` with one finger per `y` (jsdom has no `Touch` constructor, so the points are plain). */
function touchOn(target: Element, type: TouchType, ...ys: number[]) {
  const points = ys.map((y, identifier) => ({ identifier, target, clientX: 100, clientY: y }) as unknown as Touch);
  target.dispatchEvent(new TouchEvent(type, { bubbles: true, touches: points, changedTouches: points }));
}

/** A touch event on the page. */
const touch = (type: TouchType, ...ys: number[]) => touchOn(document.body, type, ...ys);

/** A one-finger pull from y = 100 down by `distance` px; the indicator follows at half of it. */
function pull(distance: number) {
  touch("touchstart", 100);
  touch("touchmove", 110);
  touch("touchmove", 100 + distance);
}

const release = () => touch("touchend");
const indicator = () => document.querySelector<HTMLElement>("[data-ptr]")!;
const phase = () => indicator().dataset.ptr;
const touchListeners = (spy: { mock: { calls: unknown[][] } }) => spy.mock.calls.filter(([type]) => TOUCH_EVENTS.includes(String(type)));
const elapse = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));
/** The two animation frames after which the handler starts. */
const frames = () => elapse(32);
/** Literal values of legacy release `index-BWBs2Kjq` (not whatever the constants say): settle 340, spin 450, exit 260. */
const SPIN_HOLD_MS = 790;
const EXIT_MS = 260;
const HIDDEN = "translate(-50%, -60px) rotate(0deg) scale(1)";

/** `transition` as the engine keeps it once written (jsdom drops the default `ease` and trailing zeros). */
function normalized(transition: string): string {
  const probe = document.createElement("div");
  probe.style.transition = transition;
  return probe.style.transition;
}
const SETTLE = normalized("transform 340ms var(--ease-out), opacity 204ms ease");
const EXIT = normalized("transform 260ms ease, opacity 260ms ease");

describe("PullToRefresh", () => {
  it("renders an aria-hidden indicator that rests hidden", () => {
    render(<PullToRefresh />);
    expect(indicator().getAttribute("aria-hidden")).toBe("true");
    expect(phase()).toBe("idle");
  });

  it("attaches no listener without a handler for the address", () => {
    onRefresh("/saved");
    const added = vi.spyOn(window, "addEventListener");
    render(<PullToRefresh />);

    expect(touchListeners(added)).toEqual([]);
    pull(200);
    expect(phase()).toBe("idle");
    expect(haptics()).toEqual([]);
  });

  it("attaches passive listeners with a handler and removes them on unmount", () => {
    onRefresh("/");
    const added = vi.spyOn(window, "addEventListener");
    const removed = vi.spyOn(window, "removeEventListener");
    const { unmount } = render(<PullToRefresh />);

    expect(touchListeners(added).map(([type, , options]) => [type, options])).toEqual(TOUCH_EVENTS.map((type) => [type, { passive: true }]));
    unmount();
    expect(touchListeners(removed).map(([type]) => type)).toEqual(TOUCH_EVENTS);
  });

  it("starts listening when a handler registers late and stops when it leaves", async () => {
    const added = vi.spyOn(window, "addEventListener");
    const removed = vi.spyOn(window, "removeEventListener");
    render(<PullToRefresh />);
    expect(touchListeners(added)).toEqual([]);

    const handler = vi.fn(() => Promise.resolve());
    let remove = () => undefined as void;
    act(() => {
      remove = registerRefresh("/", handler);
    });
    expect(touchListeners(added).map(([type]) => type)).toEqual(TOUCH_EVENTS);
    pull(200);
    release();
    await frames();
    expect(handler).toHaveBeenCalledTimes(1);

    act(() => remove());
    expect(touchListeners(removed).map(([type]) => type)).toEqual(TOUCH_EVENTS);
  });

  it("calls the handler registered last for the address", async () => {
    const first = onRefresh("/");
    render(<PullToRefresh />);
    const second = vi.fn(() => Promise.resolve());
    act(() => {
      unregister.push(registerRefresh("/", second));
    });

    pull(200);
    release();
    await elapse(PULL_MIN_SPIN_MS);
    expect(first).not.toHaveBeenCalled();
    expect(second).toHaveBeenCalledTimes(1);
  });

  it.each([
    ["/map", ""],
    ["/settings", ""],
    ["/", "pick=city"],
    ["/saved", "step=report"],
    ["/filters", ""],
    ["/listing/42", ""],
  ])("never starts on %s?%s", (pathname, search) => {
    address.pathname = pathname;
    address.search = search;
    const handler = onRefresh(pathname);
    const added = vi.spyOn(window, "addEventListener");
    render(<PullToRefresh />);

    expect(touchListeners(added)).toEqual([]);
    pull(200);
    release();
    expect(haptics()).toEqual([]);
    expect(handler).not.toHaveBeenCalled();
  });

  it.each(["/", "/saved", "/saved/history", "/radars"])("refreshes the root tab %s", async (pathname) => {
    address.pathname = pathname;
    const handler = onRefresh(pathname);
    render(<PullToRefresh />);

    pull(200);
    release();
    await frames();
    expect(handler).toHaveBeenCalledTimes(1);
    await elapse(SPIN_HOLD_MS + EXIT_MS);
    expect(phase()).toBe("idle");
  });

  it("does not start when the page is scrolled at the touch", () => {
    const handler = onRefresh("/");
    render(<PullToRefresh />);

    vi.stubGlobal("scrollY", 1);
    touch("touchstart", 100);
    // Back at the top while the finger is down (the momentum ran out): still not a pull.
    vi.stubGlobal("scrollY", 0);
    touch("touchmove", 300);
    expect(phase()).toBe("idle");
    release();
    expect(haptics()).toEqual([]);
    expect(handler).not.toHaveBeenCalled();
  });

  it.each(["locked", "sheet-open", "listing-open"])("does not start while body has %s", (name) => {
    const handler = onRefresh("/");
    render(<PullToRefresh />);
    document.body.classList.add(name);

    pull(200);
    expect(phase()).toBe("idle");
    release();
    expect(haptics()).toEqual([]);
    expect(handler).not.toHaveBeenCalled();
  });

  it("follows at half the finger, at most 110 px, and arms at 72 px with one light impact", () => {
    onRefresh("/");
    render(<PullToRefresh />);

    touch("touchstart", 100);
    touch("touchmove", 243);
    expect(phase()).toBe("pulling");
    expect(indicator().style.opacity).toBe("1");
    expect(haptics()).toEqual([]);

    touch("touchmove", 244);
    expect(phase()).toBe("armed");
    expect(indicator().style.transform).toBe("translate(-50%, 12px) rotate(180deg) scale(1)");
    expect(haptics()).toEqual(["HapticFeedback.impactOccurred(light)"]);

    touch("touchmove", 500);
    expect(indicator().style.transform).toBe("translate(-50%, 50px) rotate(180deg) scale(1)");
    expect(haptics()).toHaveLength(1);

    touch("touchmove", 200);
    expect(phase()).toBe("pulling");
    touch("touchmove", 260);
    expect(phase()).toBe("armed");
    expect(haptics()).toEqual(["HapticFeedback.impactOccurred(light)", "HapticFeedback.impactOccurred(light)"]);
  });

  it("turns and grows the arrow with the pull: the poses for nothing, half and the full trigger (WP-90)", () => {
    expect(pullPose(0)).toEqual({ px: 0, rot: 0, scale: 0.6 });
    expect(pullPose(36)).toEqual({ px: 36, rot: 90, scale: 0.8 });
    expect(pullPose(72)).toEqual({ px: 72, rot: 180, scale: 1 });
    expect(pullPose(110)).toEqual({ px: 110, rot: 180, scale: 1 });

    onRefresh("/");
    render(<PullToRefresh />);
    touch("touchstart", 100);
    touch("touchmove", 172);
    expect(indicator().style.transform).toBe("translate(-50%, -24px) rotate(90deg) scale(0.8)");
    expect(indicator().style.transition).toBe("none");
    touch("touchmove", 104);
    expect(indicator().style.opacity).toBe("0");
  });

  it("springs back short of the trigger in 340 ms, keeping the turn and the scale, without a refresh", async () => {
    const handler = onRefresh("/");
    render(<PullToRefresh />);

    touch("touchstart", 100);
    touch("touchmove", 172);
    release();
    expect(phase()).toBe("idle");
    expect(indicator().style.transform).toBe("translate(-50%, -60px) rotate(90deg) scale(0.8)");
    expect(indicator().style.opacity).toBe("0");
    expect(indicator().style.transition).toBe(SETTLE);
    await elapse(1000);
    expect(handler).not.toHaveBeenCalled();
  });

  it("settles on legacy's spring where the engine takes linear(), else on --ease-out", () => {
    expect(settleEasing()).toBe("var(--ease-out)");
    vi.stubGlobal("CSS", { supports: (property: string, value: string) => property === "transition-timing-function" && value === "linear(0, 1)" });
    expect(settleEasing()).toBe(SPRING_EASING);
    expect(SPRING_EASING.match(/\d%/g)).toHaveLength(27);
    vi.stubGlobal("CSS", { supports: () => false });
    expect(settleEasing()).toBe("var(--ease-out)");
    vi.stubGlobal("CSS", {});
    expect(settleEasing()).toBe("var(--ease-out)");

    vi.stubGlobal("CSS", { supports: () => true });
    onRefresh("/");
    render(<PullToRefresh />);
    pull(200);
    release();
    expect(indicator().style.transition).toBe(normalized(`transform 340ms ${SPRING_EASING}, opacity 204ms ease`));
    expect(indicator().style.transition).toContain("linear(");
  });

  it("settles into the spinner from the arrow's angle, starts the handler two frames later, holds 790 ms and shrinks out in 260 ms", async () => {
    const handler = onRefresh("/");
    render(<PullToRefresh />);

    touch("touchstart", 100);
    touch("touchmove", 260);
    touch("touchmove", 252);
    release();
    expect(phase()).toBe("refreshing");
    expect(indicator().style.transform).toBe("translate(-50%, 4px) rotate(180deg) scale(1)");
    expect(indicator().style.opacity).toBe("1");
    expect(indicator().style.transition).toBe(SETTLE);
    expect(handler).not.toHaveBeenCalled();

    await elapse(16);
    expect(handler).not.toHaveBeenCalled();
    await elapse(16);
    expect(handler).toHaveBeenCalledTimes(1);

    await elapse(SPIN_HOLD_MS - 33);
    expect(phase()).toBe("refreshing");
    expect(indicator().style.opacity).toBe("1");
    await elapse(1);
    expect(indicator().style.transform).toBe("translate(-50%, -4px) rotate(180deg) scale(0.5)");
    expect(indicator().style.opacity).toBe("0");
    expect(indicator().style.transition).toBe(EXIT);
    expect(phase()).toBe("refreshing");

    await elapse(EXIT_MS - 1);
    expect(phase()).toBe("refreshing");
    await elapse(1);
    expect(phase()).toBe("idle");
    expect(indicator().style.transform).toBe(HIDDEN);
    expect(indicator().style.transition).toBe("none");
  });

  it("keeps the old minimum constant out of the timing: PULL_MIN_SPIN_MS is 450", () => {
    expect(PULL_MIN_SPIN_MS).toBe(450);
  });

  it("a refresh cut short by leaving the address puts the indicator away", async () => {
    onRefresh("/", () => new Promise(() => undefined));
    const { rerender } = render(<PullToRefresh />);

    pull(200);
    release();
    expect(phase()).toBe("refreshing");
    expect(indicator().style.opacity).toBe("1");

    address.pathname = "/map";
    rerender(<PullToRefresh />);
    expect(phase()).toBe("idle");
    expect(indicator().style.opacity).toBe("0");
    await elapse(SPIN_HOLD_MS + EXIT_MS);
    expect(phase()).toBe("idle");
  });

  it("spins as long as a slower handler runs", async () => {
    onRefresh("/", () => new Promise((resolve) => setTimeout(resolve, 1200)));
    render(<PullToRefresh />);

    pull(200);
    release();
    await elapse(32 + 1199);
    expect(phase()).toBe("refreshing");
    expect(indicator().style.opacity).toBe("1");
    // The handler answers at 1 232 ms, past the 790: the exit starts at once.
    await elapse(2);
    expect(indicator().style.opacity).toBe("0");
    await elapse(EXIT_MS);
    expect(phase()).toBe("idle");
  });

  it("ignores pulls during a refresh", async () => {
    const handler = onRefresh("/", () => new Promise((resolve) => setTimeout(resolve, 1000)));
    render(<PullToRefresh />);

    pull(200);
    release();
    await frames();
    pull(200);
    release();
    await frames();
    expect(handler).toHaveBeenCalledTimes(1);
    expect(haptics()).toHaveLength(1);

    await elapse(1000 + EXIT_MS);
    expect(phase()).toBe("idle");
    pull(200);
    release();
    await frames();
    expect(handler).toHaveBeenCalledTimes(2);
  });

  it("settles after a rejected handler and reports it", async () => {
    const failure = new Error("refresh failed");
    onRefresh("/", () => Promise.reject(failure));
    render(<PullToRefresh />);

    pull(200);
    release();
    await elapse(SPIN_HOLD_MS + EXIT_MS);
    expect(phase()).toBe("idle");
    expect(recentErrors()).toEqual([{ error: failure, context: { kind: "rejection", source: "pull-to-refresh" } }]);
  });

  it("resets on a second finger", () => {
    const handler = onRefresh("/");
    render(<PullToRefresh />);

    pull(200);
    expect(phase()).toBe("armed");
    touch("touchstart", 300, 120);
    expect(phase()).toBe("idle");
    touch("touchmove", 400, 120);
    release();
    expect(handler).not.toHaveBeenCalled();

    touch("touchstart", 100, 120);
    touch("touchmove", 300, 320);
    expect(phase()).toBe("idle");
    release();
    expect(handler).not.toHaveBeenCalled();
  });

  it("resets when the page scrolls under the pull", () => {
    const handler = onRefresh("/");
    render(<PullToRefresh />);

    pull(200);
    expect(phase()).toBe("armed");
    vi.stubGlobal("scrollY", 5);
    touch("touchmove", 320);
    expect(phase()).toBe("idle");
    release();
    expect(handler).not.toHaveBeenCalled();
  });

  it("resets when the pull turns into a scroll up", () => {
    const handler = onRefresh("/");
    render(<PullToRefresh />);

    pull(200);
    expect(phase()).toBe("armed");
    touch("touchmove", 80);
    expect(phase()).toBe("idle");
    release();
    expect(handler).not.toHaveBeenCalled();
  });

  it("comes out from under the top bar", () => {
    onRefresh("/");
    const bar = document.createElement("header");
    bar.dataset.topbar = "search-list";
    vi.spyOn(bar, "getBoundingClientRect").mockReturnValue({ bottom: 96 } as DOMRect);
    document.body.append(bar);
    render(<PullToRefresh />);

    touch("touchstart", 100);
    expect(indicator().style.top).toBe("96px");
  });

  it("follows a pull whose element leaves the page under the finger, as a card photo that fails to load", async () => {
    const handler = onRefresh("/");
    render(<PullToRefresh />);
    const photo = document.body.appendChild(document.createElement("img"));

    touchOn(photo, "touchstart", 100);
    touchOn(photo, "touchmove", 140);
    expect(phase()).toBe("pulling");
    // The browser keeps sending the touch to the element it started on; detached, its events no longer reach `window`.
    photo.remove();
    touchOn(photo, "touchmove", 300);
    expect(phase()).toBe("armed");
    expect(haptics()).toEqual(["HapticFeedback.impactOccurred(light)"]);

    const removed = vi.spyOn(photo, "removeEventListener");
    touchOn(photo, "touchend");
    expect(phase()).toBe("refreshing");
    expect(touchListeners(removed).map(([type]) => type)).toEqual(["touchmove", "touchend", "touchcancel"]);
    await frames();
    expect(handler).toHaveBeenCalledTimes(1);
  });

  it("lets go of the touched element when it unmounts in the middle of a pull", () => {
    onRefresh("/");
    const { unmount } = render(<PullToRefresh />);
    const photo = document.body.appendChild(document.createElement("img"));
    const removed = vi.spyOn(photo, "removeEventListener");

    touchOn(photo, "touchstart", 100);
    touchOn(photo, "touchmove", 300);
    unmount();
    expect(touchListeners(removed).map(([type]) => type)).toEqual(["touchmove", "touchend", "touchcancel"]);
  });

  it("stops listening when the address leaves the tab", () => {
    const handler = onRefresh("/");
    const removed = vi.spyOn(window, "removeEventListener");
    const { rerender } = render(<PullToRefresh />);

    address.pathname = "/map";
    rerender(<PullToRefresh />);
    expect(touchListeners(removed).map(([type]) => type)).toEqual(TOUCH_EVENTS);
    pull(200);
    release();
    expect(handler).not.toHaveBeenCalled();
  });
});

describe("PullToRefresh: the kick of a tap on the active tab (WP-90, BR-APP-123)", () => {
  it("comes in from under the top bar, small and transparent, and spins as after a released pull", async () => {
    const handler = onRefresh("/");
    const bar = document.createElement("header");
    bar.dataset.topbar = "search-list";
    vi.spyOn(bar, "getBoundingClientRect").mockReturnValue({ bottom: 88 } as DOMRect);
    document.body.append(bar);
    render(<PullToRefresh />);

    act(() => kickRefresh());
    expect(indicator().style.top).toBe("88px");
    expect(phase()).toBe("refreshing");
    expect(indicator().style.transform).toBe("translate(-50%, 4px) rotate(0deg) scale(1)");
    expect(indicator().style.opacity).toBe("1");
    expect(indicator().style.transition).toBe(SETTLE);
    expect(haptics()).toEqual([]);

    await frames();
    expect(handler).toHaveBeenCalledTimes(1);
    await elapse(SPIN_HOLD_MS - 33);
    expect(indicator().style.opacity).toBe("1");
    await elapse(1 + EXIT_MS);
    expect(phase()).toBe("idle");
    expect(indicator().style.transform).toBe(HIDDEN);
  });

  it("a handler still running when the address changes under it is not started again beside it (review of WP-90)", async () => {
    let finish: () => void = () => undefined;
    const handler = onRefresh(
      "/",
      () =>
        new Promise<void>((resolve) => {
          finish = resolve;
        }),
    );
    const view = render(<PullToRefresh />);
    act(() => kickRefresh());
    await frames();
    expect(handler).toHaveBeenCalledTimes(1);

    // A layer parameter over the feed turns the pull off: the effect runs again while the handler still runs.
    expect(pullAllowedAt("/", new URLSearchParams("pick=city"))).toBe(false);
    address.search = "pick=city";
    view.rerender(<PullToRefresh />);
    expect(phase()).toBe("idle");
    act(() => kickRefresh());
    await frames();
    expect(handler).toHaveBeenCalledTimes(1);

    await act(async () => finish());
    act(() => kickRefresh());
    await frames();
    expect(handler).toHaveBeenCalledTimes(2);
  });

  it("a kick cut short in its two frames calls no handler, and leaves no timer behind", async () => {
    const handler = onRefresh("/");
    const view = render(<PullToRefresh />);
    act(() => kickRefresh());
    view.unmount();
    await frames();
    await elapse(2000);
    expect(handler).not.toHaveBeenCalled();
    expect(vi.getTimerCount()).toBe(0);
  });

  it("starts from the small transparent pose, laid out before the settle", () => {
    onRefresh("/");
    render(<PullToRefresh />);
    const poses: string[] = [];
    vi.spyOn(indicator(), "offsetWidth", "get").mockImplementation(() => {
      poses.push(`${indicator().style.transform} | ${indicator().style.opacity} | ${indicator().style.transition}`);
      return 40;
    });

    act(() => kickRefresh());
    expect(poses).toEqual(["translate(-50%, -20px) rotate(0deg) scale(0.5) | 0 | none"]);
  });

  it("ignores a kick while a refresh runs, by a pull or a kick", async () => {
    const handler = onRefresh("/", () => new Promise((resolve) => setTimeout(resolve, 1000)));
    render(<PullToRefresh />);

    pull(200);
    release();
    act(() => kickRefresh());
    await frames();
    act(() => kickRefresh());
    await frames();
    expect(handler).toHaveBeenCalledTimes(1);

    await elapse(1000 + EXIT_MS);
    act(() => kickRefresh());
    await frames();
    expect(handler).toHaveBeenCalledTimes(2);
  });

  it("takes a kick on «Настройки», which has a handler but no pull", async () => {
    address.pathname = "/settings";
    const handler = onRefresh("/settings");
    const added = vi.spyOn(window, "addEventListener");
    render(<PullToRefresh />);

    expect(touchListeners(added)).toEqual([]);
    pull(200);
    release();
    expect(phase()).toBe("idle");

    act(() => kickRefresh());
    await frames();
    expect(handler).toHaveBeenCalledTimes(1);
  });

  it("does nothing without a handler for the address, and stops listening when the handler leaves", async () => {
    render(<PullToRefresh />);
    act(() => kickRefresh());
    expect(phase()).toBe("idle");

    const handler = vi.fn(() => Promise.resolve());
    let remove = () => undefined as void;
    act(() => {
      remove = registerRefresh("/", handler);
    });
    act(() => remove());
    act(() => kickRefresh());
    await frames();
    expect(handler).not.toHaveBeenCalled();
    expect(phase()).toBe("idle");
  });

  it("marks the indicator for the compositor, as legacy's .ptr", () => {
    render(<PullToRefresh />);
    expect(indicator().className).toContain("will-change-[transform,opacity]");
  });
});
