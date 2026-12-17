import { LANDED, type Scene, sceneOfStep, type ShownStep, timedScenes } from "./scene";
import { holdScroll } from "./scrollHold";

const TRAVEL_MS = 800;
const REST_MS = 350;
const GATHER_MS = 700;
const GROW_MS = 700;
const FLIGHT_MS = TRAVEL_MS + REST_MS + GATHER_MS;
/** Fewer frames than this in the first half second of the flight: the device draws it at under 30 fps (BR-LND-019). */
const PROBE_MS = 500;
const PROBE_FRAMES = 15;

/** Where the posts stop around the phone: the centre from the phone's top middle and the width, in phone widths. */
const around = [
  { x: -0.8, y: 0.4, width: 0.56, turn: -7 },
  { x: 0.8, y: 0.34, width: 0.54, turn: 6 },
  { x: -1.3, y: 0.8, width: 0.5, turn: 4 },
  { x: 1.3, y: 0.76, width: 0.56, turn: -4 },
  { x: -0.78, y: 1.2, width: 0.54, turn: 6 },
  { x: 0.8, y: 1.24, width: 0.56, turn: -7 },
  { x: -0.6, y: 1.6, width: 0.46, turn: 3 },
] as const;

const centre = (rect: DOMRect) => ({ x: rect.left + rect.width / 2, y: rect.top + rect.height / 2 });

/** One flight per post: from its place to the phone's side, a rest there, then into the first card's photo. */
function flyPosts(story: HTMLElement, phone: HTMLElement, target: HTMLElement): Animation[] {
  const frame = phone.getBoundingClientRect();
  const photo = target.getBoundingClientRect();
  const goal = centre(photo);

  return Array.from(story.querySelectorAll<HTMLElement>("[data-post]")).flatMap((post, index) => {
    const rect = post.getBoundingClientRect();
    if (rect.width === 0) return [];
    const from = centre(rect);
    const stop = around[index % around.length];
    const aside = {
      translate: `${frame.left + frame.width / 2 + stop.x * frame.width - from.x}px ${frame.top + stop.y * frame.width - from.y}px`,
      rotate: `${stop.turn}deg`,
      scale: String((stop.width * frame.width) / rect.width),
      opacity: 1,
    };
    return post.animate([
      { translate: "0px 0px", opacity: 1, easing: "cubic-bezier(.3, 0, .2, 1)" },
      { ...aside, offset: TRAVEL_MS / FLIGHT_MS },
      { ...aside, offset: (TRAVEL_MS + REST_MS) / FLIGHT_MS, easing: "cubic-bezier(.5, 0, .3, 1)" },
      {
        translate: `${goal.x - from.x}px ${goal.y - from.y}px`,
        rotate: "0deg",
        scale: String((photo.width * 0.6) / rect.width),
        opacity: 0,
      },
    ], { duration: FLIGHT_MS, fill: "forwards" });
  });
}

export type Show = { playFrom: (step: ShownStep) => void; stop: () => void };

/**
 * The timed show of touch screens (LND-023). It starts once, when the phone's top passes 40 % of the viewport, so
 * that the held page shows nearly the whole phone (D30): the posts fly into the first card, the phone grows, then the
 * steps play by the clock. The simple version goes straight to the map.
 */
export function playShow(
  story: HTMLElement,
  { simple, forced }: { simple: boolean; forced: boolean },
  onScene: (scene: Scene) => void,
): Show {
  const phone = story.querySelector<HTMLElement>("[data-phone]");
  const timers: number[] = [];
  let flights: Animation[] = [];
  let release = () => {};
  let probe = 0;
  let observer: IntersectionObserver | undefined;
  let slow = simple;

  const later = (run: () => void, delay: number) => timers.push(window.setTimeout(run, delay));

  /** Ends whatever plays. The posts' animations are cancelled: the landed scene hides the posts by itself. */
  function clear() {
    cancelAnimationFrame(probe);
    for (const timer of timers.splice(0)) window.clearTimeout(timer);
    for (const flight of flights.splice(0)) flight.cancel();
    release();
  }

  function finishSimply() {
    slow = true;
    // The styles show the posts again: they never flew.
    document.documentElement.dataset.simple = "";
    clear();
    onScene(sceneOfStep("map"));
  }

  /** A tap on a step plays the show from there; the simple version only shows the step's result. */
  function playFrom(step: ShownStep) {
    observer?.disconnect();
    clear();
    if (slow) return onScene(sceneOfStep(step));
    const start = timedScenes.find((row) => row[1] === step)?.[0] ?? 0;
    onScene({ step, beat: 0 });
    for (const [at, next, beat] of timedScenes) {
      if (at > start) later(() => onScene({ step: next, beat }), at - start);
    }
  }

  function probeFrames() {
    const started = performance.now();
    let frames = 0;
    const count = (now: number) => {
      frames += 1;
      if (now - started < PROBE_MS) probe = requestAnimationFrame(count);
      // A hidden tab draws no frames: that says nothing about the device.
      else if (frames < PROBE_FRAMES && !document.hidden) finishSimply();
    };
    probe = requestAnimationFrame(count);
  }

  function start() {
    const target = phone?.querySelector<HTMLElement>("[data-first-photo]");
    if (slow || !phone || !target) return finishSimply();

    release = holdScroll();
    flights = flyPosts(story, phone, target);
    if (!forced) probeFrames();
    // Timers, not the animations' promises: those wait for frames, which a hidden tab does not get.
    later(() => onScene({ step: "posts", beat: LANDED }), FLIGHT_MS);
    later(() => playFrom("feed"), FLIGHT_MS + GROW_MS);
  }

  if (phone && typeof IntersectionObserver !== "undefined") {
    if (!simple) onScene({ step: "posts", beat: 0 });
    observer = new IntersectionObserver((entries) => {
      const arrived = entries.find((entry) => entry.isIntersecting);
      if (!arrived) return;
      observer?.disconnect();
      // Reached from below, the posts would fly out of sight.
      if (arrived.boundingClientRect.top < 0) playFrom("feed");
      else start();
    }, simple ? { threshold: 0.3 } : { rootMargin: "0px 0px -60% 0px" });
    observer.observe(phone);
  } else {
    finishSimply();
  }

  return {
    playFrom,
    stop: () => {
      observer?.disconnect();
      clear();
    },
  };
}
