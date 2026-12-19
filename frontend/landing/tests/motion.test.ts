import { afterEach, beforeEach, expect, it, vi } from "vitest";

import type { Scene } from "../lib/motion/scene";
import { holdScroll } from "../lib/motion/scrollHold";
import { followThemeColor } from "../lib/motion/themeColor";
import { playShow } from "../lib/motion/v2Show";

type Observer = { options?: IntersectionObserverInit; fire: (isIntersecting: boolean, top?: number) => void; stopped: boolean };
let observers: Observer[];
let animate: ReturnType<typeof vi.fn>;
let hidden = false;
const running: { stop: () => void }[] = [];

beforeEach(() => {
  vi.useFakeTimers();
  observers = [];
  hidden = false;
  vi.stubGlobal("IntersectionObserver", class {
    readonly record: Observer;
    constructor(callback: (entries: { isIntersecting: boolean; boundingClientRect: { top: number } }[]) => void, options?: IntersectionObserverInit) {
      this.record = { options, stopped: false, fire: (isIntersecting, top = 0) => callback([{ isIntersecting, boundingClientRect: { top } }]) };
      observers.push(this.record);
    }
    observe() {}
    disconnect() { this.record.stopped = true; }
  });
  vi.spyOn(document, "hidden", "get").mockImplementation(() => hidden);
  animate = vi.fn(() => ({ cancel: vi.fn() }));
  Element.prototype.animate = animate as unknown as Element["animate"];
  vi.spyOn(Element.prototype, "getBoundingClientRect").mockReturnValue(new DOMRect(10, 10, 100, 100));
  document.body.innerHTML = `<section><i data-post></i><i data-post></i><div data-phone><b data-first-photo></b></div></section>`;
});

afterEach(() => {
  for (const show of running.splice(0)) show.stop();
  vi.useRealTimers();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  delete document.documentElement.dataset.simple;
  document.head.innerHTML = "";
  document.body.innerHTML = "";
});

function startShow({ simple = false, forced = false } = {}) {
  const scenes: string[] = [];
  const story = document.querySelector("section")!;
  const show = playShow(story, { simple, forced }, ({ step, beat }: Scene) => scenes.push(`${step} ${beat}`));
  running.push(show);
  return { show, scenes };
}

const wheelIsHeld = () => !window.dispatchEvent(new WheelEvent("wheel", { cancelable: true }));

it("plays once from the trigger: posts, then the steps by the clock", () => {
  const { scenes } = startShow();
  expect(scenes).toEqual(["posts 0"]);
  expect(observers[0].options).toEqual({ rootMargin: "0px 0px -60% 0px" });
  observers[0].fire(false);
  expect(animate).not.toHaveBeenCalled();

  observers[0].fire(true);
  expect(animate).toHaveBeenCalledTimes(2);
  expect(observers[0].stopped).toBe(true);
  expect(wheelIsHeld()).toBe(true);

  vi.advanceTimersByTime(1850);
  expect(scenes).toEqual(["posts 0", "posts 1"]);
  expect(wheelIsHeld()).toBe(true);
  vi.advanceTimersByTime(700);
  expect(scenes.at(-1)).toBe("feed 0");
  expect(wheelIsHeld()).toBe(false);
  vi.advanceTimersByTime(60_000);
  expect(scenes.slice(-3)).toEqual(["map 0", "map 1", "map 2"]);
});

it("replays from a chosen step and stops the running clock", () => {
  const { show, scenes } = startShow();
  show.playFrom("map");
  expect(scenes).toEqual(["posts 0", "map 0"]);
  expect(observers[0].stopped).toBe(true);
  show.playFrom("feed");
  vi.advanceTimersByTime(2500);
  expect(scenes.slice(2)).toEqual(["feed 0", "feed 1"]);

  show.stop();
  vi.advanceTimersByTime(60_000);
  expect(scenes).toHaveLength(4);
});

it("plays the steps without a flight or a hold when the phone is reached from below", () => {
  const { scenes } = startShow();
  observers[0].fire(true, -700);
  expect(animate).not.toHaveBeenCalled();
  expect(wheelIsHeld()).toBe(false);
  expect(scenes).toEqual(["posts 0", "feed 0"]);
  vi.advanceTimersByTime(60_000);
  expect(scenes.slice(-3)).toEqual(["map 0", "map 1", "map 2"]);
});

it("goes straight to the map in the simple version, and a step shows its result", () => {
  const { show, scenes } = startShow({ simple: true });
  expect(scenes).toEqual([]);
  expect(observers[0].options).toEqual({ threshold: 0.3 });
  observers[0].fire(true);
  expect(scenes).toEqual(["map 2"]);
  expect(animate).not.toHaveBeenCalled();
  expect(wheelIsHeld()).toBe(false);
  show.playFrom("filters");
  expect(scenes).toEqual(["map 2", "filters 5"]);
});

it.each([
  ["a device that draws too few frames falls back to the simple version", false, false, true],
  ["a hidden tab says nothing about the device", true, false, false],
  ["?anim=on plays on any device", false, true, false],
])("%s", (_name, tabHidden, forced, simple) => {
  // One frame in 100 ms: ten in a second.
  vi.stubGlobal("requestAnimationFrame", (run: FrameRequestCallback) => window.setTimeout(() => run(performance.now()), 100));
  vi.stubGlobal("cancelAnimationFrame", (id: number) => window.clearTimeout(id));
  hidden = tabHidden;
  const { scenes } = startShow({ forced });
  observers[0].fire(true);
  vi.advanceTimersByTime(700);
  expect(document.documentElement.dataset.simple).toBe(simple ? "" : undefined);
  expect(scenes).toEqual(simple ? ["posts 0", "map 2"] : ["posts 0"]);
  expect(wheelIsHeld()).toBe(!simple);
  if (simple) expect(animate.mock.results.every(({ value }) => value.cancel.mock.calls.length === 1)).toBe(true);
});

it("lets the scroll go after five seconds, or when the page is hidden", () => {
  holdScroll();
  vi.advanceTimersByTime(4999);
  expect(wheelIsHeld()).toBe(true);
  expect(document.documentElement.style.overflow).toBe("hidden");
  vi.advanceTimersByTime(1);
  expect(wheelIsHeld()).toBe(false);
  expect(document.documentElement.style.overflow).toBe("");

  holdScroll();
  hidden = true;
  document.dispatchEvent(new Event("visibilitychange"));
  expect(wheelIsHeld()).toBe(false);
});

it("holds only the keys that scroll, and never those of a control", () => {
  document.body.innerHTML = "<button></button>";
  const release = holdScroll();
  const press = (target: Element, key: string) =>
    !target.dispatchEvent(new KeyboardEvent("keydown", { key, bubbles: true, cancelable: true }));
  expect(press(document.body, "PageDown")).toBe(true);
  expect(press(document.body, "Tab")).toBe(false);
  expect(press(document.querySelector("button")!, " ")).toBe(false);
  release();
  expect(press(document.body, "PageDown")).toBe(false);
});

it("turns the browser's toolbar white after the dark scene and dark again on the way back", () => {
  document.head.innerHTML = `<meta name="theme-color" content="#0e0e10">`;
  const meta = document.querySelector("meta")!;
  const stop = followThemeColor(document.querySelector("section")!, "#0e0e10");
  observers[0].fire(false);
  expect(meta.content).toBe("#0e0e10");
  observers[0].fire(true);
  expect(meta.content).toBe("#ffffff");
  observers[0].fire(false);
  expect(meta.content).toBe("#0e0e10");
  observers[0].fire(true);
  stop();
  expect(meta.content).toBe("#0e0e10");
});
