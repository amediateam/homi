/**
 * The state of the first scene (D23). `posts`: the posts are gathering; `feed`, `filters` and `map`: what the phone
 * shows; `lock`: the lock screen of LND-011. A beat is one change inside a step.
 */
export type SceneStep = "posts" | "feed" | "filters" | "map" | "lock";
export type Scene = { step: SceneStep; beat: number };
/** The three steps of «Как приложение». */
export const shownSteps = ["feed", "filters", "map"] as const;
export type ShownStep = (typeof shownSteps)[number];
type Row = readonly [at: number, step: SceneStep, beat: number, boundary?: "after"];

/** Posts: the card has landed. Feed: scrolled to the next cards. Map: the example flat is chosen. */
export const LANDED = 1;
export const FEED_SCROLLED = 1;
export const PIN_CHOSEN = 1;
/** Map: the phone answers the visitor (LND-008). */
export const LIVE = 2;

/** The beats of the filter sheet, in order; a later beat keeps what the earlier ones chose. */
export const filterBeat = { open: 0, rooms: 1, scrolled: 2, firstDistrict: 3, secondDistrict: 4, noAgents: 5 } as const;

/** v1: shares of the scene's scroll, at legacy's step positions (`03b` LND-022, LND-008). */
export const scrollScenes: readonly Row[] = [
  [0, "posts", 0],
  [0.175, "posts", LANDED],
  [0.331, "feed", 0],
  [0.375, "feed", FEED_SCROLLED],
  [0.489, "filters", filterBeat.open],
  [0.546, "filters", filterBeat.rooms],
  [0.587, "filters", filterBeat.scrolled],
  [0.669, "filters", filterBeat.firstDistrict],
  [0.711, "filters", filterBeat.secondDistrict],
  [0.752, "filters", filterBeat.noAgents],
  [0.817, "map", 0],
  [0.876, "map", PIN_CHOSEN],
  [0.9256, "map", LIVE, "after"],
];

/** v2: milliseconds since the steps began (LND-023). */
export const timedScenes: readonly Row[] = [
  [0, "feed", 0],
  [550, "feed", FEED_SCROLLED],
  [2900, "filters", filterBeat.open],
  [4900, "filters", filterBeat.rooms],
  [5800, "filters", filterBeat.scrolled],
  [7500, "filters", filterBeat.firstDistrict],
  [8350, "filters", filterBeat.secondDistrict],
  [9200, "filters", filterBeat.noAgents],
  [11_400, "map", 0],
  [13_500, "map", PIN_CHOSEN],
  [15_500, "map", LIVE],
];

/** What the clock brings after a moment of the show, and when. */
export function nextTimed({ step, beat }: Scene): (Scene & { delay: number }) | null {
  const index = timedScenes.findIndex((row) => row[1] === step && row[2] === beat);
  const next = index === -1 ? undefined : timedScenes[index + 1];
  return next ? { step: next[1], beat: next[2], delay: next[0] - timedScenes[index][0] } : null;
}

export const isLive = ({ step, beat }: Scene) => step === "map" && beat === LIVE;

/** v1 leaves the live map a little earlier than it enters it, so that the phone never flickers on the border. */
export function keepsLive(progress: number, wasLive: boolean): boolean {
  return wasLive && progress > 0.9008;
}

export function sceneAt(rows: readonly Row[], at: number): Scene {
  let [, step, beat] = rows[0];
  for (const [from, nextStep, nextBeat, boundary] of rows) {
    if (at < from || (boundary === "after" && at === from)) break;
    step = nextStep;
    beat = nextBeat;
  }
  return { step, beat };
}

/** A step as it looks at its end. */
export function sceneOfStep(step: ShownStep): Scene {
  return { step, beat: Math.max(...timedScenes.filter((row) => row[1] === step).map((row) => row[2])) };
}

/** The lock phase comes on past 5 % of its scroll and goes off at 2 %, so that it never flickers on the border. */
export function isLocked(phase: number, locked: boolean): boolean {
  return phase > (locked ? 0.02 : 0.05);
}

/** BR-LND-014: the first push at 12 % of the phase, then one every 17 %. */
export function pushesAt(phase: number, total: number): number {
  // 1e-9: 0.12 + 0.17 must count as the second push in floating point.
  return Math.min(total, Math.max(0, Math.floor((phase - 0.12) / 0.17 + 1e-9) + 1));
}
