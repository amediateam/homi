/** How the first scene plays (LND-021 … LND-024): by scrolling, by a clock, or laid out with no motion at all. */
export type Display = "v1" | "v2" | "static";

export type DisplayEnv = {
  search: string;
  coarsePointer: boolean;
  reducedMotion: boolean;
  /** `animation-timeline: view()` together with `timeline-scope`. */
  scrollTimelines: boolean;
  /** `Element.animate` and IntersectionObserver. */
  timedAnimations: boolean;
  android: boolean;
  cores: number;
  memory: number;
  height: number;
};

/**
 * BR-LND-018 and BR-LND-019. Below 500 px of height (a small or a zoomed window) the pinned scene of v1 would cut its
 * own text, so a mouse gets the static layout there. The inline script runs this function's source, so it may not name
 * anything outside itself.
 */
export function chooseDisplay(env: DisplayEnv): { display: Display; simple: boolean } {
  const query = new URLSearchParams(env.search);
  const version = query.get("v");
  if (version === "2" || (env.coarsePointer && version !== "1")) {
    const forced = query.get("anim");
    const weak = env.android && (env.cores <= 4 || env.memory <= 2);
    const simple = forced === "on"
      ? false
      : forced === "off" || env.reducedMotion || weak || env.height < 500 || !env.timedAnimations;
    return { display: "v2", simple };
  }
  const pinned = env.scrollTimelines && !env.reducedMotion && env.height >= 500;
  return { display: pinned ? "v1" : "static", simple: false };
}

/**
 * Sets the version on `<html>` before the first paint (D24), and `data-save-data` where the posts' photos are not
 * requested. It holds no request data.
 */
export const displayBootScript = `{
  var chooseDisplay = (${chooseDisplay.toString()});
  var matches = function (query) { return window.matchMedia(query).matches; };
  var supports = function (rule) { return Boolean(window.CSS && CSS.supports && CSS.supports(rule)); };
  var choice = chooseDisplay({
    search: location.search,
    coarsePointer: matches("(pointer: coarse)"),
    reducedMotion: matches("(prefers-reduced-motion: reduce)"),
    scrollTimelines: supports("animation-timeline: view()") && supports("timeline-scope: --a"),
    timedAnimations: typeof Element.prototype.animate === "function" && "IntersectionObserver" in window,
    android: /Android/.test(navigator.userAgent),
    cores: navigator.hardwareConcurrency || 8,
    memory: navigator.deviceMemory || 8,
    height: window.innerHeight
  });
  document.documentElement.dataset.display = choice.display;
  if (choice.simple) document.documentElement.dataset.simple = "";
  var network = navigator.connection;
  if (network && (network.saveData || /2g/.test(network.effectiveType))) document.documentElement.dataset.saveData = "";
}`;
