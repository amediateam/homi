import { afterEach, expect, it, vi } from "vitest";

import { chooseDisplay, displayBootScript, type DisplayEnv } from "../lib/motion/display";

const mouse: DisplayEnv = {
  search: "",
  coarsePointer: false,
  reducedMotion: false,
  scrollTimelines: true,
  timedAnimations: true,
  android: false,
  cores: 8,
  memory: 8,
  height: 860,
};
const touch: DisplayEnv = { ...mouse, coarsePointer: true, android: true, height: 780 };

afterEach(() => {
  vi.unstubAllGlobals();
  delete document.documentElement.dataset.display;
  delete document.documentElement.dataset.simple;
  delete document.documentElement.dataset.saveData;
});

it.each<[string, DisplayEnv, string]>([
  ["a mouse", mouse, "v1"],
  ["a mouse without scroll timelines", { ...mouse, scrollTimelines: false }, "static"],
  ["a mouse with reduced motion", { ...mouse, reducedMotion: true }, "static"],
  ["a mouse with ?v=2", { ...mouse, search: "?v=2" }, "v2"],
  ["a finger", touch, "v2"],
  ["a finger with ?v=1", { ...touch, search: "?s=tg&v=1" }, "v1"],
  ["a finger with an unknown ?v", { ...touch, search: "?v=3" }, "v2"],
])("%s gets %s", (_name, env, display) => {
  expect(chooseDisplay(env)).toEqual({ display, simple: false });
});

it.each<[string, Partial<DisplayEnv>, boolean]>([
  ["reduced motion", { reducedMotion: true }, true],
  ["four cores on Android", { cores: 4 }, true],
  ["two gigabytes on Android", { memory: 2 }, true],
  ["four cores elsewhere", { cores: 4, memory: 2, android: false }, false],
  ["a 499 px viewport", { height: 499 }, true],
  ["a 500 px viewport", { height: 500 }, false],
  ["no Element.animate or IntersectionObserver", { timedAnimations: false }, true],
  ["?anim=off", { search: "?anim=off" }, true],
  ["?anim=on against reduced motion", { search: "?anim=on", reducedMotion: true }, false],
])("v2 with %s: simple is %s", (_name, change, simple) => {
  expect(chooseDisplay({ ...touch, ...change })).toEqual({ display: "v2", simple });
});

it("marks <html> before the first paint", () => {
  vi.stubGlobal("matchMedia", (query: string) => ({ matches: query === "(pointer: coarse)" }));
  vi.stubGlobal("CSS", { supports: () => false });
  vi.stubGlobal("navigator", { userAgent: "Android", hardwareConcurrency: 2, connection: { saveData: false, effectiveType: "slow-2g" } });

  new Function(displayBootScript)();

  expect(document.documentElement.dataset).toMatchObject({ display: "v2", simple: "", saveData: "" });
});

it("falls back to the static layout in a browser without CSS.supports", () => {
  vi.stubGlobal("matchMedia", () => ({ matches: false }));
  vi.stubGlobal("CSS", undefined);

  new Function(displayBootScript)();

  expect(document.documentElement.dataset.display).toBe("static");
  expect(document.documentElement.dataset.simple).toBeUndefined();
});
