import { expect, it } from "vitest";

import {
  filterBeat,
  isLive,
  isLocked,
  LANDED,
  LIVE,
  nextTimed,
  PIN_CHOSEN,
  pushesAt,
  sceneAt,
  sceneOfStep,
  scrollScenes,
  shownSteps,
  timedScenes,
} from "../lib/motion/scene";
import { lockScrollOffset, stepScrollOffset, v1StateAt } from "../lib/motion/v1Scroll";

/** The scene of `app/story.css` in an 860 px viewport. */
const geometry = { height: 9200, timeline: 6950, viewport: 860 };
const length = geometry.timeline - geometry.viewport;
const phaseStart = length + 250;
const phaseLength = geometry.height - geometry.timeline - 250;

it.each([
  [0, "posts", 0],
  [0.2, "posts", LANDED],
  [0.34, "feed", 0],
  [0.489, "filters", filterBeat.open],
  [0.7, "filters", filterBeat.firstDistrict],
  [0.8, "filters", filterBeat.noAgents],
  [0.82, "map", 0],
  [0.9, "map", PIN_CHOSEN],
  [1, "map", LIVE],
])("at %s of the scroll the scene is %s %s", (at, step, beat) => {
  expect(sceneAt(scrollScenes, at)).toEqual({ step, beat });
});

it("plays the steps by the clock in the order of the list", () => {
  expect(sceneAt(timedScenes, 0)).toEqual({ step: "feed", beat: 0 });
  expect(sceneAt(timedScenes, 2899)).toEqual({ step: "feed", beat: 1 });
  expect(sceneAt(timedScenes, 2900)).toEqual({ step: "filters", beat: filterBeat.open });
  expect(sceneAt(timedScenes, 60_000)).toEqual({ step: "map", beat: LIVE });
  expect([...new Set(timedScenes.map(([, step]) => step))]).toEqual([...shownSteps]);
});

it("keeps both tables in ascending order", () => {
  for (const rows of [scrollScenes, timedScenes]) {
    const starts = rows.map(([at]) => at);
    expect(starts).toEqual(starts.toSorted((a, b) => a - b));
  }
});

it("shows a step as it looks at its end", () => {
  expect(sceneOfStep("filters")).toEqual({ step: "filters", beat: filterBeat.noAgents });
  expect(sceneOfStep("map")).toEqual({ step: "map", beat: LIVE });
});

it("says what the clock brings next", () => {
  expect(nextTimed({ step: "feed", beat: 1 })).toEqual({ step: "filters", beat: filterBeat.open, delay: 2350 });
  expect(nextTimed({ step: "map", beat: LIVE })).toBeNull();
  expect(nextTimed({ step: "posts", beat: 0 })).toBeNull();
});

it("locks past 5 % and unlocks at 2 %", () => {
  expect([isLocked(0.05, false), isLocked(0.051, false)]).toEqual([false, true]);
  expect([isLocked(0.021, true), isLocked(0.02, true)]).toEqual([true, false]);
});

it.each([[0.11, 0], [0.12, 1], [0.28, 1], [0.29, 2], [0.46, 3], [0.63, 4], [1, 4]])("at %s of the lock phase %s pushes lie there", (phase, count) => {
  expect(pushesAt(phase, 4)).toBe(count);
  expect(pushesAt(phase, 2)).toBe(Math.min(2, count));
});

const live = { step: "map", beat: LIVE } as const;
const lock = { step: "lock", beat: 0 } as const;

it("keeps the live map before the lock phase", () => {
  expect(v1StateAt(-500, geometry, null)).toMatchObject({ step: "posts", beat: 0 });
  expect(v1StateAt(length + 200, geometry, null)).toMatchObject(live);
  expect(v1StateAt(phaseStart + phaseLength * 0.04, geometry, live).step).toBe("map");
  expect(v1StateAt(phaseStart + phaseLength * 0.04, geometry, lock).step).toBe("lock");
  expect(v1StateAt(phaseStart + phaseLength * 0.5, geometry, live)).toMatchObject({ step: "lock", lockPhase: 0.5 });
});

it.each([
  ["is still scripted at 0.9256", 0.9256, null, PIN_CHOSEN],
  ["comes on past 0.9256", 0.925601, null, LIVE],
  ["is on at 0.926", 0.926, null, LIVE],
  ["stays on down to 0.9008", 0.901, live, LIVE],
  ["goes off at 0.9008", 0.9008, live, PIN_CHOSEN],
  ["goes off at 0.9", 0.9, live, PIN_CHOSEN],
])("the live map %s", (_name, at, was, beat) => {
  expect(v1StateAt(length * at, geometry, was)).toMatchObject({ step: "map", beat });
});

it("leads the step list and the cue to a place where their screen is on", () => {
  for (const step of shownSteps) {
    expect(v1StateAt(stepScrollOffset(step, geometry), geometry, null).step).toBe(step);
  }
  expect(isLive(v1StateAt(stepScrollOffset("map", geometry), geometry, null))).toBe(true);
  const locked = v1StateAt(lockScrollOffset(geometry), geometry, null);
  expect(locked.step).toBe("lock");
  expect(pushesAt(locked.lockPhase, 4)).toBe(1);
});
