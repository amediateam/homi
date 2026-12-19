import type { Scene, ShownStep } from "./scene";
import { isLive, isLocked, keepsLive, LIVE, sceneAt, scrollScenes } from "./scene";

/** The still map before the lock phase, in px of scroll (LND-011). */
const LOCK_DWELL = 250;
/** Time constant of the smoothing and the fastest the scene may follow the wheel, in px per ms. */
const SMOOTH_MS = 90;
const MAX_SPEED = 9;

export type V1State = Scene & { lockPhase: number };

type Geometry = { top: number; height: number; timeline: number; viewport: number };

/** What the scene shows when it has been scrolled by `scrolled` px. */
export function v1StateAt(scrolled: number, { height, timeline, viewport }: Omit<Geometry, "top">, was: Scene | null): V1State {
  const length = timeline - viewport;
  const progress = Math.min(1, Math.max(0, scrolled / length));
  const phase = (scrolled - length - LOCK_DWELL) / (height - timeline - LOCK_DWELL);
  if (isLocked(phase, was?.step === "lock")) return { step: "lock", beat: 0, lockPhase: phase };
  const scene = keepsLive(progress, was !== null && isLive(was)) ? { step: "map", beat: LIVE } as const : sceneAt(scrollScenes, progress);
  return { ...scene, lockPhase: phase };
}

/** Where the cue leads: a little into the lock phase (LND-010). */
export function lockScrollOffset({ height, timeline, viewport }: Omit<Geometry, "top">): number {
  return timeline - viewport + LOCK_DWELL + (height - timeline - LOCK_DWELL) * 0.15;
}

/**
 * Where a step begins, for the links of the step list; a little past the border, so that the step is on. «Карта» leads
 * to the live map, which is what the visitor asks for.
 */
export function stepScrollOffset(step: ShownStep, { timeline, viewport }: Omit<Geometry, "top">): number {
  const rows = scrollScenes.filter((row) => row[1] === step);
  const start = (step === "map" ? rows.at(-1) : rows[0])?.[0] ?? 0;
  return (timeline - viewport) * (start + 0.01);
}

export function storyGeometry(story: HTMLElement): Geometry {
  const rect = story.getBoundingClientRect();
  const timeline = story.querySelector<HTMLElement>("[data-story-timeline]");
  return { top: rect.top, height: rect.height, timeline: timeline?.offsetHeight ?? rect.height, viewport: window.innerHeight };
}

/**
 * Follows the scroll of the first scene. The CSS animations run on the view timeline of the invisible
 * `[data-story-timeline]`; shifting that element lets them trail the wheel softly (LND-022). `?motion=raw` and touch
 * devices follow the scroll exactly.
 */
export function followScroll(story: HTMLElement, onState: (state: V1State) => void): () => void {
  const timeline = story.querySelector<HTMLElement>("[data-story-timeline]");
  const smooth = timeline !== null
    && window.matchMedia("(hover: hover) and (pointer: fine)").matches
    && new URLSearchParams(window.location.search).get("motion") !== "raw";
  let shown: number | null = null;
  let frame = 0;
  let last = 0;
  let state: V1State | null = null;

  function tick(now: number) {
    frame = 0;
    const geometry = storyGeometry(story);
    const scrolled = -geometry.top;
    const inside = scrolled > -geometry.viewport && scrolled < geometry.height;
    const elapsed = Math.min(64, last ? now - last : 16);
    last = now;
    if (!smooth || !inside || shown === null) {
      shown = scrolled;
    } else {
      const wanted = (scrolled - shown) * (1 - Math.exp(-elapsed / SMOOTH_MS));
      const limit = MAX_SPEED * elapsed;
      shown += Math.max(-limit, Math.min(limit, wanted));
      if (Math.abs(scrolled - shown) < 0.5) shown = scrolled;
    }
    if (smooth) timeline.style.top = `${scrolled - shown}px`;

    state = v1StateAt(shown, geometry, state);
    onState(state);
    if (shown !== scrolled) request();
    else last = 0;
  }

  function request() {
    frame ||= requestAnimationFrame(tick);
  }

  request();
  window.addEventListener("scroll", request, { passive: true });
  window.addEventListener("resize", request);
  return () => {
    cancelAnimationFrame(frame);
    window.removeEventListener("scroll", request);
    window.removeEventListener("resize", request);
    timeline?.style.removeProperty("top");
  };
}
